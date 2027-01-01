<?php

namespace App\Actions\Dashboard;

use App\Actions\Server\Security\ManageAptRepositories;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\SiteStatus;
use App\Enums\SslStatus;
use App\Models\Deployment;
use App\Models\HostedDomain;
use App\Models\Metric;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Site;
use App\Models\Ssl;
use App\Services\Monitoring\RemoteMonitor\RemoteMonitor;
use App\Services\Monitoring\VitoAgent\VitoAgent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use stdClass;

/**
 * @phpstan-type KeyWarning array{label: string, uri: string, status: string, days: ?int, expires_at: ?string}
 * @phpstan-type ServerHealth array{
 *     server: Server,
 *     cpu: ?float,
 *     memory: ?float,
 *     disk: ?float,
 *     load: ?float,
 *     disk_full: bool,
 *     reboot_required: bool,
 *     updates: int,
 *     security_updates: int,
 *     held_back: int,
 *     kernel: int,
 *     key_warnings: list<KeyWarning>,
 *     stopped_services: Collection<int, Service>,
 *     not_reporting_since: ?CarbonInterface,
 * }
 * @phpstan-type Certificate array{ssl: Ssl, server: Server, site: ?Site, domain: string}
 * @phpstan-type AttentionItem array{server_id: int, key: string, tone: string, title: string, detail: string, server: string, at: ?string, at_is_minimum: bool, href: string}
 * @phpstan-type SiteItem array{id: int, domain: string, tone: string, note: ?string}
 * @phpstan-type Badge array{tone: string, label: string}
 * @phpstan-type Inventory array{
 *     servers: list<array{id: int, name: string, ip: string, os: string, sites_count: int, badges: list<Badge>}>,
 *     sites: list<array{server_id: int, server: string, sites: list<array{id: int, domain: string, noted: bool}>}>,
 *     site_count: int,
 * }
 */
class GetDashboardOverview
{
    private const TTL = 60;

    private const DISK_FULL_PERCENT = 90;

    private const LIVE_METRIC_MINUTES = 15;

    private const ONSET_WINDOW_MINUTES = 7 * 24 * 60 + 10;

    private const CERTIFICATE_EXPIRY_DAYS = 14;

    /**
     * @return array<string, mixed>
     */
    public function get(Project $project): array
    {
        return Cache::remember(self::cacheKey($project->id), self::TTL, fn (): array => $this->build($project));
    }

    /**
     * @return Inventory
     */
    public function inventory(Project $project): array
    {
        $servers = Server::query()
            ->where('project_id', $project->id)
            ->orderBy('name')
            ->get(['id', 'name', 'ip', 'os', 'status']);
        $serverIds = $servers->pluck('id')->all();

        $sites = Site::query()
            ->without('isolatedUser')
            ->whereIn('server_id', $serverIds)
            ->orderBy('domain')
            ->toBase()
            ->get(['id', 'server_id', 'domain', 'status']);
        $notedIds = $this->unfinishedDeployments($serverIds)->keys()
            ->merge($this->domainsWithExpiringCertificate($serverIds)->pluck('site_id'))
            ->flip();
        $notedStatuses = [SiteStatus::INSTALLING->value, SiteStatus::DELETING->value, SiteStatus::INSTALLATION_FAILED->value];

        $byServer = [];
        foreach ($sites as $site) {
            $byServer[$site->server_id][] = [
                'id' => $site->id,
                'domain' => $site->domain,
                'noted' => $notedIds->has($site->id) || in_array($site->status, $notedStatuses, true),
            ];
        }

        return [
            'servers' => $servers->map(fn (Server $server): array => [
                'id' => $server->id,
                'name' => $server->name,
                'ip' => $server->ip,
                'os' => $server->os->getLabel(),
                'sites_count' => count($byServer[$server->id] ?? []),
                'badges' => $this->statusBadges($server->status),
            ])->values()->all(),
            'sites' => $servers
                ->filter(fn (Server $server): bool => isset($byServer[$server->id]))
                ->map(fn (Server $server): array => [
                    'server_id' => $server->id,
                    'server' => $server->name,
                    'sites' => $byServer[$server->id],
                ])->values()->all(),
            'site_count' => $sites->count(),
        ];
    }

    /**
     * @param  Inventory  $inventory
     * @return ?array<string, mixed>
     */
    public function cached(Project $project, array $inventory): ?array
    {
        $overview = Cache::get(self::cacheKey($project->id));

        if ($overview === null || $this->identity($overview) === $this->identity($inventory)) {
            return $overview;
        }

        Cache::forget(self::cacheKey($project->id));

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function identity(array $payload): array
    {
        return [
            'servers' => array_map(fn (array $server): array => Arr::only($server, ['id', 'name', 'ip', 'os']), $payload['servers']),
            'sites' => array_map(fn (array $group): array => [$group['server_id'], array_column($group['sites'], 'domain', 'id')], $payload['sites']),
        ];
    }

    public static function forget(int $projectId): void
    {
        Cache::forget(self::cacheKey($projectId));

        foreach (array_keys(GetFleetResources::RANGES) as $range) {
            Cache::forget(GetFleetResources::cacheKey($projectId, $range));
        }
    }

    private static function cacheKey(int $projectId): string
    {
        return "dashboard:{$projectId}:overview";
    }

    /**
     * @return array<string, mixed>
     */
    private function build(Project $project): array
    {
        $health = $this->loadServers($project)->map(fn (Server $server): array => $this->health($server));
        $serverIds = $health->keys()->all();

        $sites = Site::query()
            ->without('isolatedUser')
            ->whereIn('server_id', $serverIds)
            ->orderBy('domain')
            ->get(['id', 'server_id', 'domain', 'status', 'updated_at'])
            ->keyBy('id');
        $deployments = $this->unfinishedDeployments($serverIds)
            ->reject(fn (Deployment $deployment): bool => $sites->get($deployment->site_id)?->status === SiteStatus::INSTALLATION_FAILED);
        $domains = $this->domainsWithExpiringCertificate($serverIds);
        $certificates = $this->certificates($health, $sites, $domains);

        $servers = $this->servers($health, $sites);
        $attention = collect($this->attention($health, $sites, $deployments, $certificates));
        $siteGroups = $this->sites($health, $sites, $deployments, $domains);
        $siteTones = collect($siteGroups)->flatMap(fn (array $group): array => $group['sites'])->countBy('tone');
        $serverTones = collect($servers)->countBy('tone');
        $attentionTones = $attention->countBy('tone');

        return [
            'generated_at' => now()->toIso8601String(),
            'servers' => $servers,
            'server_counts' => [
                'critical' => $serverTones->get('danger', 0),
                'warning' => $serverTones->get('warning', 0),
                'healthy' => $serverTones->get('success', 0),
            ],
            'current' => [
                'cpu' => $this->average($health, 'cpu'),
                'memory' => $this->average($health, 'memory'),
                'disk' => $this->average($health, 'disk'),
            ],
            'attention' => $attention->map(fn (array $item): array => Arr::except($item, 'server_id'))->all(),
            'attention_counts' => [
                'critical' => $attentionTones->get('danger', 0),
                'warning' => $attentionTones->get('warning', 0),
                'servers' => $attention->unique('server_id')->count(),
            ],
            'updates' => [
                'pending' => $health->sum('updates'),
                'security' => $health->sum('security_updates'),
                'kernel' => $health->sum('kernel'),
                'unchecked' => $health->filter(fn (array $item): bool => $item['server']->isReady() && $item['server']->last_update_check === null)->count(),
                'reboot_required' => $health->where('reboot_required', true)->count(),
            ],
            'certificates_expiring' => $certificates->count(),
            'sites' => $siteGroups,
            'site_counts' => [
                'total' => $sites->count(),
                'healthy' => $siteTones->get('success', 0),
                'warning' => $siteTones->get('warning', 0),
                'error' => $siteTones->get('danger', 0),
                'deploying' => $siteTones->get('info', 0),
                'failed_deployments' => $deployments->where('status', DeploymentStatus::FAILED)->count(),
            ],
        ];
    }

    /**
     * @return Collection<int, Server>
     */
    private function loadServers(Project $project): Collection
    {
        $servers = Server::query()
            ->where('project_id', $project->id)
            ->select(['id', 'project_id', 'name', 'ip', 'os', 'status', 'updates', 'kernel_updates', 'last_update_check', 'feature_data'])
            ->addSelect(['latest_metric_id' => Metric::query()
                ->select('id')
                ->whereColumn('server_id', 'servers.id')
                ->latest()
                ->latest('id')
                ->limit(1)])
            ->with('services:id,server_id,name,status,updated_at')
            ->orderBy('name')
            ->get();

        $metrics = Metric::query()
            ->whereIn('id', $servers->pluck('latest_metric_id')->filter())
            ->get()
            ->keyBy('server_id');

        return $servers
            ->each(fn (Server $server): Server => $server->setRelation('latestMetric', $metrics->get($server->id)))
            ->keyBy('id')
            ->toBase();
    }

    /**
     * @return ServerHealth
     */
    private function health(Server $server): array
    {
        /** @var ?Metric $latest */
        $latest = $server->getRelation('latestMetric');
        $live = $latest !== null && $this->isRecent($latest->created_at) ? $latest : null;
        $disk = $this->percent($live?->disk_used, $live?->disk_total);
        $counts = $server->updateCounts();

        return [
            'server' => $server,
            'cpu' => $live?->cpu_usage_percent === null ? null : round($live->cpu_usage_percent, 1),
            'memory' => $this->percent($live?->memory_used, $live?->memory_total),
            'disk' => $disk,
            'load' => $live?->load,
            'disk_full' => $disk !== null && $disk >= self::DISK_FULL_PERCENT,
            'reboot_required' => (bool) $latest?->reboot_required,
            'updates' => $counts['installable'],
            'security_updates' => collect($server->packageUpdates())
                ->filter(fn (array $package): bool => $package['security']
                    && ($package['kind'] === 'regular' || ($package['kind'] === 'held_back' && $package['approved'])))
                ->count(),
            'held_back' => $counts['awaiting_approval'],
            'kernel' => $counts['kernel'],
            'key_warnings' => app(ManageAptRepositories::class)->keyWarnings($server),
            'stopped_services' => $server->services
                ->whereIn('status', [ServiceStatus::STOPPED, ServiceStatus::FAILED, ServiceStatus::INSTALLATION_FAILED])
                ->values()
                ->toBase(),
            'not_reporting_since' => $live === null ? $this->notReportingSince($server, $latest) : null,
        ];
    }

    private function notReportingSince(Server $server, ?Metric $latest): ?CarbonInterface
    {
        $monitoring = $server->services
            ->whereIn('name', [RemoteMonitor::id(), VitoAgent::id()])
            ->firstWhere('status', ServiceStatus::READY);

        if ($server->status !== ServerStatus::READY || $monitoring === null) {
            return null;
        }
        if ($latest !== null) {
            return $latest->created_at;
        }

        return $this->isRecent($monitoring->updated_at) ? null : $monitoring->updated_at;
    }

    private function isRecent(CarbonInterface $at): bool
    {
        return $at->isAfter(now()->subMinutes(self::LIVE_METRIC_MINUTES));
    }

    private function percent(?float $used, ?float $total): ?float
    {
        return $used === null || ! $total ? null : round($used / $total * 100, 1);
    }

    /**
     * @param  Collection<int, ServerHealth>  $health
     */
    private function average(Collection $health, string $metric): ?float
    {
        $average = $health->avg($metric);

        return $average === null ? null : round((float) $average, 1);
    }

    /**
     * @param  list<int>  $serverIds
     * @return Collection<int, Deployment>
     */
    private function unfinishedDeployments(array $serverIds): Collection
    {
        return Deployment::query()
            ->whereIn('id', Deployment::query()
                ->selectRaw('max(id)')
                ->whereIn('site_id', $this->siteIds($serverIds))
                ->groupBy('site_id'))
            ->whereNot('status', DeploymentStatus::FINISHED)
            ->get(['id', 'site_id', 'status', 'commit_data', 'created_at', 'updated_at'])
            ->keyBy('site_id')
            ->toBase();
    }

    /**
     * @param  list<int>  $serverIds
     * @return Collection<int, HostedDomain>
     */
    private function domainsWithExpiringCertificate(array $serverIds): Collection
    {
        return HostedDomain::query()
            ->whereIn('site_id', $this->siteIds($serverIds))
            ->whereHas('ssl', fn (Builder $query): Builder => $query
                ->where('status', SslStatus::CREATED)
                ->where('expires_at', '<=', $this->certificateDeadline()))
            ->with('ssl:id,site_id,server_id,domains,expires_at')
            ->orderBy('id')
            ->get(['id', 'site_id', 'ssl_id', 'domain'])
            ->toBase();
    }

    /**
     * @param  list<int>  $serverIds
     * @return Builder<Site>
     */
    private function siteIds(array $serverIds): Builder
    {
        return Site::query()->select('id')->whereIn('server_id', $serverIds);
    }

    private function certificateDeadline(): Carbon
    {
        return now()->addDays(self::CERTIFICATE_EXPIRY_DAYS);
    }

    /**
     * @param  Collection<int, ServerHealth>  $health
     * @param  Collection<int, Site>  $sites
     * @param  Collection<int, HostedDomain>  $domains
     * @return Collection<int, Certificate>
     */
    private function certificates(Collection $health, Collection $sites, Collection $domains): Collection
    {
        $certificates = [];

        foreach ($domains->unique('ssl_id') as $domain) {
            $site = $sites[$domain->site_id];
            $ssl = $domain->ssl;
            if ($ssl === null) {
                continue;
            }

            $serverLevel = $ssl->site_id === null;
            $certificates[$ssl->id] = [
                'ssl' => $ssl,
                'server' => ($serverLevel ? $health->get($ssl->server_id) ?? $health[$site->server_id] : $health[$site->server_id])['server'],
                'site' => $serverLevel ? null : $site,
                'domain' => $serverLevel ? Arr::first((array) $ssl->domains) ?? $domain->domain : $domain->domain,
            ];
        }

        $serverLevel = Ssl::activeServerLevel($health->keys()->all())
            ->where('expires_at', '<=', $this->certificateDeadline())
            ->get(['id', 'site_id', 'server_id', 'domains', 'expires_at']);

        foreach ($serverLevel as $ssl) {
            $server = $health[$ssl->server_id]['server'];
            $certificates[$ssl->id] ??= [
                'ssl' => $ssl,
                'server' => $server,
                'site' => null,
                'domain' => Arr::first((array) $ssl->domains) ?? $server->name,
            ];
        }

        return collect($certificates);
    }

    /**
     * @param  Collection<int, ServerHealth>  $health
     * @param  Collection<int, Site>  $sites
     * @return list<array<string, mixed>>
     */
    private function servers(Collection $health, Collection $sites): array
    {
        $siteCounts = $sites->countBy('server_id');

        return $health->map(fn (array $item, int $id): array => [
            'id' => $id,
            'name' => $item['server']->name,
            'ip' => $item['server']->ip,
            'os' => $item['server']->os->getLabel(),
            'tone' => $this->serverTone($item),
            'cpu' => $item['cpu'],
            'memory' => $item['memory'],
            'disk' => $item['disk'],
            'load' => $item['load'],
            'sites_count' => $siteCounts->get($id, 0),
            'updates' => $item['updates'],
            'updates_checked' => $item['server']->last_update_check !== null,
            'security_updates' => $item['security_updates'],
            'badges' => $this->badges($item),
        ])->values()->all();
    }

    /**
     * @param  ServerHealth  $item
     */
    private function serverTone(array $item): string
    {
        $status = $item['server']->status;

        return match (true) {
            $item['disk_full'],
            $item['stopped_services']->isNotEmpty(),
            $status === ServerStatus::DISCONNECTED,
            $status === ServerStatus::INSTALLATION_FAILED => 'danger',
            $status === ServerStatus::INSTALLING => 'info',
            $item['not_reporting_since'] !== null,
            $item['security_updates'] > 0,
            $item['reboot_required'],
            $item['key_warnings'] !== [] => 'warning',
            default => 'success',
        };
    }

    /**
     * @param  ServerHealth  $item
     * @return list<Badge>
     */
    private function badges(array $item): array
    {
        $badges = $this->statusBadges($item['server']->status);

        if ($item['disk_full']) {
            $badges[] = ['tone' => 'danger', 'label' => 'Disk '.round($item['disk']).'%'];
        }

        foreach ($item['stopped_services'] as $service) {
            $badges[] = ['tone' => 'danger', 'label' => $this->serviceLabel($service).($service->status === ServiceStatus::INSTALLATION_FAILED ? ' not installed' : ' stopped')];
        }

        if ($item['not_reporting_since'] !== null) {
            $badges[] = ['tone' => 'warning', 'label' => 'Not reporting'];
        }

        if ($item['reboot_required']) {
            $badges[] = ['tone' => 'warning', 'label' => 'Reboot required'];
        }

        if ($item['security_updates'] > 0) {
            $badges[] = ['tone' => 'warning', 'label' => Str::plural('security update', $item['security_updates'], true)];
        }

        if ($item['key_warnings'] !== []) {
            $badges[] = ['tone' => 'warning', 'label' => 'Repo key'];
        }

        return $badges === [] ? [['tone' => 'success', 'label' => 'Healthy']] : $badges;
    }

    /**
     * @return list<Badge>
     */
    private function statusBadges(ServerStatus $status): array
    {
        return match ($status) {
            ServerStatus::DISCONNECTED => [['tone' => 'danger', 'label' => 'Disconnected']],
            ServerStatus::INSTALLATION_FAILED => [['tone' => 'danger', 'label' => 'Installation failed']],
            ServerStatus::INSTALLING => [['tone' => 'info', 'label' => 'Installing']],
            default => [],
        };
    }

    private function serviceLabel(Service $service): string
    {
        return config("service.services.{$service->name}.label") ?? $service->name;
    }

    /**
     * @param  Collection<int, ServerHealth>  $health
     * @param  Collection<int, Site>  $sites
     * @param  Collection<int, Deployment>  $deployments
     * @param  Collection<int, Certificate>  $certificates
     * @return list<AttentionItem>
     */
    private function attention(Collection $health, Collection $sites, Collection $deployments, Collection $certificates): array
    {
        $onsets = $this->onsets($health
            ->filter(fn (array $item): bool => $item['disk_full'] || $item['reboot_required'])
            ->keys()
            ->all());
        $groups = array_fill_keys(['disk', 'service', 'deployment', 'site', 'not-reporting', 'security', 'reboot', 'key', 'certificate', 'held-back'], []);

        foreach ($health as $id => $item) {
            $server = $item['server'];
            $checkedAt = $server->last_update_check?->toIso8601String();

            if ($item['disk_full']) {
                $groups['disk'][] = $this->item(
                    "disk-{$id}", 'danger', 'Disk almost full',
                    'Disk usage is at '.round($item['disk']).'% on / — '.Number::fileSize($server->getRelation('latestMetric')->disk_free_in_bytes, 1).' free',
                    $server, $this->link($server, '/monitoring'), ...$this->onset($onsets->get($id), 'disk_since'),
                );
            }

            foreach ($item['stopped_services'] as $service) {
                $notInstalled = $service->status === ServiceStatus::INSTALLATION_FAILED;
                $groups['service'][] = $this->item(
                    "service-{$service->id}", 'danger', $notInstalled ? 'Service installation failed' : 'Service stopped',
                    $this->serviceLabel($service).($notInstalled ? ' could not be installed' : ' is not running'),
                    $server, $this->link($server, '/services'), $service->updated_at->toIso8601String(),
                );
            }

            if ($item['not_reporting_since'] !== null) {
                $groups['not-reporting'][] = $this->item(
                    "not-reporting-{$id}", 'warning', 'Not reporting',
                    $server->getRelation('latestMetric') === null ? 'No readings stored' : 'No reading in the last '.self::LIVE_METRIC_MINUTES.' minutes',
                    $server, $this->link($server, '/monitoring'), $item['not_reporting_since']->toIso8601String(),
                );
            }

            if ($item['security_updates'] > 0) {
                $groups['security'][] = $this->item(
                    "security-{$id}", 'warning', 'Security updates pending',
                    Str::plural('security update', $item['security_updates'], true).($item['security_updates'] === 1 ? ' is' : ' are').' waiting to be installed',
                    $server, $this->link($server, '/security/updates'), $checkedAt,
                );
            }

            if ($item['reboot_required']) {
                $groups['reboot'][] = $this->item(
                    "reboot-{$id}", 'warning', 'Reboot required', 'A kernel or critical package update needs a restart',
                    $server, $this->link($server), ...$this->onset($onsets->get($id), 'reboot_since'),
                );
            }

            if ($item['held_back'] > 0) {
                $groups['held-back'][] = $this->item(
                    "held-back-{$id}", 'warning', 'Packages held back',
                    Str::plural('package', $item['held_back'], true).($item['held_back'] === 1 ? ' needs approval before it' : ' need approval before they').' can be upgraded',
                    $server, $this->link($server, '/security/updates'), $checkedAt,
                );
            }
        }

        $keyWarnings = $health
            ->flatMap(fn (array $item): array => array_map(fn (array $warning): array => [$item['server'], $warning], $item['key_warnings']))
            ->sortBy(fn (array $pair): array => [
                $pair[1]['status'] !== 'expired',
                $pair[1]['expires_at'] === null ? PHP_INT_MAX : Carbon::parse($pair[1]['expires_at'])->getTimestamp(),
            ]);

        foreach ($keyWarnings as [$server, $warning]) {
            $groups['key'][] = $this->item(
                "key-{$server->id}-{$warning['label']}-{$warning['uri']}", 'warning', 'Repository key expiring',
                "Signing key for {$warning['uri']} ".($warning['status'] === 'expired' ? 'has expired' : 'expires in '.Str::plural('day', (int) $warning['days'], true)),
                $server, $this->link($server, '/security/repositories'), $server->feature_data['apt_repositories']['checked_at'] ?? null,
            );
        }

        foreach ($deployments->where('status', DeploymentStatus::FAILED) as $deployment) {
            $site = $sites[$deployment->site_id];
            $server = $health[$site->server_id]['server'];
            $message = trim(Str::before((string) ($deployment->commit_data['message'] ?? ''), "\n"));
            $groups['deployment'][] = $this->item(
                "deployment-{$deployment->id}", 'danger', 'Deployment failed', $site->domain.($message === '' ? '' : " — {$message}"),
                $server, $this->link($server, "/sites/{$site->id}"), $deployment->updated_at->toIso8601String(),
            );
        }

        foreach ($sites->where('status', SiteStatus::INSTALLATION_FAILED) as $id => $site) {
            $server = $health[$site->server_id]['server'];
            $groups['site'][] = $this->item(
                "site-{$id}", 'danger', 'Site installation failed', "{$site->domain} could not be installed",
                $server, $this->link($server, "/sites/{$id}"), $site->updated_at->toIso8601String(),
            );
        }

        foreach ($certificates as $id => ['ssl' => $ssl, 'server' => $server, 'site' => $site, 'domain' => $domain]) {
            $groups['certificate'][] = $this->item(
                "certificate-{$id}", 'warning', 'Certificate expiring',
                $site === null
                    ? "Server certificate for {$domain}: recorded expiry ".($ssl->expires_at->isPast() ? 'was ' : 'is ').$this->relative($ssl->expires_at)
                    : "{$domain} certificate {$this->expiry($ssl->expires_at)}",
                $server,
                $this->link($server, $site === null ? '/ssl' : "/sites/{$site->id}".($site->isReady() ? '/domains' : '')),
                $ssl->expires_at->copy()->subDays(self::CERTIFICATE_EXPIRY_DAYS)->toIso8601String(),
            );
        }

        return collect($groups)
            ->flatMap(fn (array $items, string $type): array => $type === 'key' ? $items : collect($items)->sortBy('at', descending: $type !== 'certificate')->values()->all())
            ->values()
            ->all();
    }

    /**
     * @return AttentionItem
     */
    private function item(string $key, string $tone, string $title, string $detail, Server $server, string $href, ?string $at, bool $atIsMinimum = false): array
    {
        return [
            'server_id' => $server->id,
            'key' => $key,
            'tone' => $tone,
            'title' => $title,
            'detail' => $detail,
            'server' => $server->name,
            'at' => $at,
            'at_is_minimum' => $atIsMinimum,
            'href' => $href,
        ];
    }

    private function link(Server $server, string $path = ''): string
    {
        return "/servers/{$server->id}".($server->isReady() ? $path : '');
    }

    /**
     * @param  list<int>  $serverIds
     * @return Collection<int, stdClass>
     */
    private function onsets(array $serverIds): Collection
    {
        if ($serverIds === []) {
            return collect();
        }

        $from = now()->subMinutes(self::ONSET_WINDOW_MINUTES);

        return Server::query()
            ->whereIn('id', $serverIds)
            ->select('id')
            ->addSelect([
                'oldest_at' => Metric::query()
                    ->selectRaw('min(created_at)')
                    ->whereColumn('server_id', 'servers.id')
                    ->where('created_at', '>=', $from),
                'disk_since' => $this->firstAfterClear($from, 'round(clear.disk_used * 100.0 / nullif(clear.disk_total, 0), 1) < '.self::DISK_FULL_PERCENT),
                'reboot_since' => $this->firstAfterClear($from, 'coalesce(clear.reboot_required, 0) = 0'),
            ])
            ->toBase()
            ->get()
            ->keyBy('id');
    }

    /**
     * @return Builder<Metric>
     */
    private function firstAfterClear(Carbon $from, string $clear): Builder
    {
        return Metric::query()
            ->selectRaw('min(created_at)')
            ->whereColumn('server_id', 'servers.id')
            ->whereRaw(
                "created_at > coalesce((select clear.created_at from metrics as clear where clear.server_id = servers.id and clear.created_at >= ? and {$clear} order by clear.created_at desc limit 1), ?)",
                [$from->format('Y-m-d H:i:s'), $from->copy()->subSecond()->format('Y-m-d H:i:s')],
            );
    }

    /**
     * @return array{at: ?string, atIsMinimum: bool}
     */
    private function onset(?stdClass $onset, string $column): array
    {
        $since = $onset?->{$column};

        return [
            'at' => $since === null ? null : Carbon::parse($since)->toIso8601String(),
            'atIsMinimum' => $since !== null && $since === $onset->oldest_at,
        ];
    }

    private function expiry(CarbonInterface $date): string
    {
        return ($date->isPast() ? 'expired ' : 'expires ').$this->relative($date);
    }

    private function relative(CarbonInterface $date): string
    {
        $difference = $date->diffForHumans(['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'skip' => 'week']);

        return $date->isPast() ? "{$difference} ago" : "in {$difference}";
    }

    /**
     * @param  Collection<int, ServerHealth>  $health
     * @param  Collection<int, Site>  $sites
     * @param  Collection<int, Deployment>  $deployments
     * @param  Collection<int, HostedDomain>  $domains
     * @return list<array{server_id: int, server: string, healthy: int, sites: list<SiteItem>}>
     */
    private function sites(Collection $health, Collection $sites, Collection $deployments, Collection $domains): array
    {
        $expiries = $domains->groupBy('site_id')
            ->map(fn (Collection $group): ?CarbonInterface => $group->min(fn (HostedDomain $domain): ?CarbonInterface => $domain->ssl?->expires_at));
        $byServer = $sites->groupBy('server_id');

        return $health
            ->filter(fn (array $item, int $id): bool => $byServer->has($id))
            ->map(function (array $item, int $id) use ($byServer, $deployments, $expiries): array {
                $items = $byServer[$id]
                    ->map(fn (Site $site): array => $this->site($site, $deployments->get($site->id), $expiries->get($site->id)))
                    ->values();

                return [
                    'server_id' => $id,
                    'server' => $item['server']->name,
                    'healthy' => $items->where('tone', 'success')->count(),
                    'sites' => $items->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return SiteItem
     */
    private function site(Site $site, ?Deployment $deployment, ?CarbonInterface $expiresAt): array
    {
        [$tone, $note] = match (true) {
            $deployment?->status === DeploymentStatus::FAILED => ['danger', 'Deployment failed'],
            $site->status === SiteStatus::INSTALLATION_FAILED => ['danger', 'Installation failed'],
            $deployment?->status === DeploymentStatus::DEPLOYING => ['info', 'Deploying · started '.$deployment->created_at->diffForHumans()],
            $site->status === SiteStatus::INSTALLING => ['info', 'Installing'],
            $site->status === SiteStatus::DELETING => ['info', 'Deleting'],
            $expiresAt !== null => ['warning', "Certificate {$this->expiry($expiresAt)}"],
            default => ['success', null],
        };

        return ['id' => $site->id, 'domain' => $site->domain, 'tone' => $tone, 'note' => $note];
    }
}
