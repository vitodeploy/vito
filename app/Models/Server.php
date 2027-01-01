<?php

namespace App\Models;

use App\Actions\Component\PurgeServerComponents;
use App\Actions\Network\ResyncNetworkSiblings;
use App\Actions\Server\CheckConnection;
use App\Actions\Server\NotifyPackageUpdatesAwaiting;
use App\Enums\ComponentType;
use App\Enums\OperatingSystem;
use App\Enums\SecurityControlStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\WebMode;
use App\Exceptions\AptSourcesUnreadable;
use App\Exceptions\SSHError;
use App\Facades\SSH;
use App\ServerFeatures\ActionInterface;
use App\Services\Webserver\Webserver;
use App\SSH\OS\AptRepositories;
use App\SSH\OS\AptSources;
use App\SSH\OS\Cron;
use App\SSH\OS\OS;
use App\SSH\OS\Security;
use App\SSH\OS\Systemd;
use App\Support\Testing\SSHFake;
use Carbon\Carbon;
use Cron\CronExpression;
use Database\Factories\ServerFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property int $project_id
 * @property int $user_id
 * @property string $name
 * @property string $ssh_user
 * @property string $ip
 * @property ?string $local_ip
 * @property int $port
 * @property OperatingSystem $os
 * @property string $type
 * @property array<string, mixed> $type_data
 * @property string $provider
 * @property int $provider_id
 * @property array<string, mixed> $provider_data
 * @property array<string, mixed> $authentication
 * @property string $public_key
 * @property ServerStatus $status
 * @property bool $auto_update
 * @property ?string $auto_update_schedule
 * @property int|float $progress
 * @property ?string $progress_step
 * @property Project $project
 * @property User $creator
 * @property ServerProvider $serverProvider
 * @property Collection<int, ServerLog> $logs
 * @property Collection<int, Site> $sites
 * @property Collection<int, Component> $components
 * @property Collection<int, Service> $services
 * @property Collection<int, Database> $databases
 * @property Collection<int, DatabaseUser> $databaseUsers
 * @property Collection<int, FirewallRule> $firewallRules
 * @property Collection<int, ServerIpAddress> $ipAddresses
 * @property Collection<int, CronJob> $cronJobs
 * @property Collection<int, Worker> $queues
 * @property Collection<int, Backup> $backups
 * @property Collection<int, SshKey> $sshKeys
 * @property string $hostname
 * @property int $updates
 * @property int $kernel_updates
 * @property ?Carbon $last_update_check
 *
 * @phpstan-import-type AptRepositoriesResult from AptRepositories
 */
class Server extends AbstractModel
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    protected $fillable = [
        'project_id',
        'user_id',
        'name',
        'ssh_user',
        'ip',
        'local_ip',
        'port',
        'os',
        'provider',
        'provider_id',
        'provider_data',
        'authentication',
        'public_key',
        'status',
        'auto_update',
        'auto_update_schedule',
        'progress',
        'progress_step',
        'updates',
        'kernel_updates',
        'last_update_check',
        'feature_data',
    ];

    protected $casts = [
        'project_id' => 'integer',
        'user_id' => 'integer',
        'port' => 'integer',
        'provider_data' => 'json',
        'authentication' => 'encrypted:json',
        'auto_update' => 'boolean',
        'progress' => 'float',
        'updates' => 'integer',
        'kernel_updates' => 'integer',
        'last_update_check' => 'datetime',
        'feature_data' => 'json',
        'os' => OperatingSystem::class,
        'status' => ServerStatus::class,
    ];

    protected $hidden = [
        'authentication',
    ];

    public bool $deleteFromProvider = true;

    /**
     * @var array{members: array<int, int>, networks: array<int, int>}
     */
    protected array $networkDeparture = ['members' => [], 'networks' => []];

    /** @var array{load_balancer_servers: list<int>, environments: list<int>, keys: list<array{id: int, server_id: int, environment_id: int, deploy_key_source_control_id: ?int, deploy_key_repository: ?string, deploy_key_id: ?string, ssh_key: ?string}>} */
    protected array $componentDeparture = ['environments' => [], 'keys' => [], 'load_balancer_servers' => []];

    public static function boot(): void
    {
        parent::boot();

        static::deleting(function (Server $server): void {
            $server->networkDeparture = app(ResyncNetworkSiblings::class)->capture($server);
        });

        static::deleted(function (Server $server): void {
            app(ResyncNetworkSiblings::class)->handle($server->networkDeparture);
            app(PurgeServerComponents::class)->handle($server->componentDeparture);
        });

        static::deleting(function (Server $server): void {
            $server->componentDeparture = app(PurgeServerComponents::class)->purge($server);
            $server->sites()->each(function ($site): void {
                /** @var Site $site */
                $site->workers()->delete();
                $site->ssls()->delete();
                $site->deployments()->delete();
                $site->deploymentScript()->delete();
            });
            $server->sites()->delete();
            $server->logs()->each(function ($log): void {
                /** @var ServerLog $log */
                $log->delete();
            });
            $server->backups()->each(function ($backup): void {
                /** @var Backup $backup */
                $backup->delete();
            });
            $server->services()->delete();
            $server->databases()->delete();
            $server->databaseUsers()->delete();
            $server->firewallRules()->delete();
            $server->cronJobs()->delete();
            $server->workers()->delete();
            $server->daemons()->delete();
            $server->sshKeys()->detach();
            if ($server->deleteFromProvider) {
                $server->provider()->delete();
            }
            $server->deleteSshKeyFiles();
        });
    }

    public function delete(): ?bool
    {
        DB::beginTransaction();
        try {
            $deleted = parent::delete();
            if ($deleted) {
                DB::commit();
            } else {
                DB::rollBack();
            }

            return $deleted;
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function isReady(): bool
    {
        return in_array($this->status, [ServerStatus::READY, ServerStatus::UPDATING]);
    }

    public function isInstalling(): bool
    {
        return in_array($this->status, [ServerStatus::INSTALLING, ServerStatus::INSTALLATION_FAILED]);
    }

    public function isInstallationFailed(): bool
    {
        return $this->status === ServerStatus::INSTALLATION_FAILED;
    }

    /**
     * @return BelongsTo<Project, covariant $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<ServerProvider, covariant $this>
     */
    public function serverProvider(): BelongsTo
    {
        return $this->belongsTo(ServerProvider::class, 'provider_id');
    }

    /**
     * @return HasMany<Component, covariant $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(Component::class);
    }

    /**
     * @return Collection<int, Component>
     */
    public function componentsUsing(Service $service): Collection
    {
        return $this->components()->with(['environment.application', 'capabilities'])->withExists('loadBalancerBackends')->get()
            ->filter(function (Component $component) use ($service): bool {
                if ($component->type === ComponentType::LOAD_BALANCER) {
                    return $service->type === 'webserver';
                }
                if ($service->type === 'firewall' && $component->load_balancer_backends_exists) {
                    return true;
                }
                $preset = $component->environment->application->presetOrNull();
                if ($preset === null) {
                    return true;
                }
                $versions = array_unique([
                    $component->environment->runtime_version ?? '',
                    $component->installed_runtime_version ?? $component->environment->runtime_version ?? '',
                ]);
                foreach ($versions as $version) {
                    $services = $preset->requiredServices($version);
                    if (array_key_exists($service->type, $services)
                        && ($services[$service->type] === null || $services[$service->type] === $service->version)) {
                        return true;
                    }
                }

                return $component->capabilities->contains(function (ComponentCapability $capability) use ($service, $preset, $versions): bool {
                    if (! isset(config('component.capabilities', [])[$capability->capability])) {
                        return true;
                    }
                    if (! in_array($service->type, $capability->handler()->requiredServices($preset), true)) {
                        return false;
                    }

                    if ($capability->capability === 'web' && $service->type === 'php' && $preset->webMode() === WebMode::FPM) {
                        return in_array($service->version, $versions, true);
                    }

                    return true;
                });
            });
    }

    /**
     * @return HasMany<ServerLog, covariant $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(ServerLog::class);
    }

    /**
     * @return HasMany<Site, covariant $this>
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /**
     * @return HasMany<IsolatedUser, covariant $this>
     */
    public function isolatedUsers(): HasMany
    {
        return $this->hasMany(IsolatedUser::class);
    }

    /**
     * @return HasMany<Service, covariant $this>
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * @return HasMany<Service, covariant $this>
     */
    public function databaseServices(): HasMany
    {
        return $this->services()->where('type', 'database');
    }

    /**
     * @return HasMany<Database, covariant $this>
     */
    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    /**
     * @return HasMany<DatabaseUser, covariant $this>
     */
    public function databaseUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }

    /**
     * @return HasMany<Ssl, covariant $this>
     */
    public function ssls(): HasMany
    {
        return $this->hasMany(Ssl::class);
    }

    /**
     * @return HasMany<FirewallRule, covariant $this>
     */
    public function firewallRules(): HasMany
    {
        return $this->hasMany(FirewallRule::class);
    }

    /**
     * @return HasMany<ServerNetworkRule, covariant $this>
     */
    public function networkRules(): HasMany
    {
        return $this->hasMany(ServerNetworkRule::class);
    }

    /**
     * @return HasMany<ServerIpAddress, covariant $this>
     */
    public function ipAddresses(): HasMany
    {
        return $this->hasMany(ServerIpAddress::class);
    }

    /**
     * @return HasMany<CronJob, covariant $this>
     */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    /**
     * @return HasMany<Worker, covariant $this>
     */
    public function workers(): HasMany
    {
        return $this->hasMany(Worker::class);
    }

    /**
     * @return HasMany<Backup, covariant $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * @return HasMany<Worker, covariant $this>
     */
    public function daemons(): HasMany
    {
        return $this->workers()->whereNull('site_id');
    }

    /**
     * @return HasMany<Metric, covariant $this>
     */
    public function metrics(): HasMany
    {
        return $this->hasMany(Metric::class);
    }

    /**
     * @return HasOne<Metric, covariant $this>
     */
    public function latestMetric(): HasOne
    {
        return $this->hasOne(Metric::class)->latestOfMany();
    }

    /**
     * @return BelongsToMany<SshKey, covariant $this>
     */
    public function sshKeys(): BelongsToMany
    {
        return $this->belongsToMany(SshKey::class, 'server_ssh_keys')
            ->withPivot('status', 'user')
            ->withTimestamps();
    }

    public function getSshUser(): string
    {
        if ($this->ssh_user) {
            return $this->ssh_user;
        }

        return config('core.ssh_user');
    }

    /**
     * @deprecated
     */
    public function isolatedUserLock(string $user): Lock
    {
        return Cache::lock("isolate:{$this->id}:{$user}", 60);
    }

    /**
     * @return list<string>
     */
    public function reservedUserNames(): array
    {
        $reserved = config('core.reserved_user_names');

        if ($this->isolatedUsers()->where('username', 'clickhouse')->exists()
            && $this->services()->where('name', 'clickhouse')->doesntExist()) {
            $reserved = array_diff($reserved, ['clickhouse']);
        }

        return array_values(array_unique([...$reserved, $this->getSshUser()]));
    }

    /**
     * @return array<string>
     */
    public function getSshUsers(): array
    {
        $users = ['root', $this->getSshUser()];
        $users = array_merge($users, $this->isolatedUsers()->pluck('username')->toArray());
        $users = array_merge($users, $this->sites()->whereNotNull('user')->pluck('user')->toArray());

        return array_values(array_unique($users));
    }

    /**
     * @return array<string>
     */
    public function sshLoginUsers(): array
    {
        $users = $this->getSshUsers();

        if (($this->feature_data['security']['root_login']['enabled'] ?? true) === false) {
            $users = array_values(array_filter($users, fn (string $user): bool => $user !== 'root'));
        }

        return $users;
    }

    public function service(string $type, mixed $version = null): ?Service
    {
        /** @var ?Service $service */
        $service = $this->services()
            ->where(function ($query) use ($type, $version): void {
                $query->where('type', $type);
                if ($version) {
                    $query->where('version', $version);
                }
            })
            ->first();

        return $service;
    }

    public function defaultService(string $type): ?Service
    {
        /** @var ?Service $service */
        $service = $this->services()
            ->where('type', $type)
            ->where('is_default', 1)
            ->first();

        if (! $service) {
            /** @var ?Service $service */
            $service = $this->services()
                ->where('type', $type)
                ->whereIn('status', [ServiceStatus::READY, ServiceStatus::STOPPED])
                ->orderBy('id')
                ->first();
            if ($service) {
                $service->is_default = true;
                $service->save();
            }
        }

        return $service;
    }

    public function ssh(?string $user = null): \App\Helpers\SSH|SSHFake
    {
        return SSH::init($this, $user);
    }

    /**
     * @return array<int, string>
     */
    public function installedPHPVersions(): array
    {
        $versions = [];
        $phps = $this->services()->where('type', 'php')->get(['version']);
        /** @var Service $php */
        foreach ($phps as $php) {
            $versions[] = $php->version;
        }

        return $versions;
    }

    /**
     * @return array<int, string>
     */
    public function installedNodejsVersions(): array
    {
        $versions = [];
        $nodes = $this->services()->where('type', 'nodejs')->get(['version']);
        /** @var Service $node */
        foreach ($nodes as $node) {
            $versions[] = $node->version;
        }

        return $versions;
    }

    public function provider(): \App\ServerProviders\ServerProvider
    {
        $providerClass = config('server-provider.providers.'.$this->provider.'.handler');

        /** @var \App\ServerProviders\ServerProvider $provider */
        $provider = new $providerClass($this->serverProvider ?? new ServerProvider, $this);

        return $provider;
    }

    public function webserver(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('webserver');
        }

        return $this->service('webserver', $version);
    }

    public function webserverHandler(): ?Webserver
    {
        $service = $this->webserver();
        if (! $service?->hasHandler()) {
            return null;
        }

        /** @var Webserver $handler */
        $handler = $service->handler();

        return $handler;
    }

    public function database(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('database');
        }

        return $this->service('database', $version);
    }

    public function firewall(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('firewall');
        }

        return $this->service('firewall', $version);
    }

    public function fail2ban(): ?Service
    {
        return $this->defaultService('fail2ban');
    }

    public function processManager(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('process_manager');
        }

        return $this->service('process_manager', $version);
    }

    public function php(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('php');
        }

        return $this->service('php', $version);
    }

    public function nodejs(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('nodejs');
        }

        return $this->service('nodejs', $version);
    }

    public function memoryDatabase(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('memory_database');
        }

        return $this->service('memory_database', $version);
    }

    public function monitoring(?string $version = null): ?Service
    {
        if ($version === null || $version === '' || $version === '0') {
            return $this->defaultService('monitoring');
        }

        return $this->service('monitoring', $version);
    }

    /**
     * @return array{public_key: string, public_key_path: string, private_key_path: string, next_public_key_path: string, next_private_key_path: string, previous_public_key_path: string}
     */
    public function sshKey(): array
    {
        /** @var FilesystemAdapter $storageDisk */
        $storageDisk = Storage::disk(config('core.key_pairs_disk'));

        return [
            'public_key' => str(Storage::disk(config('core.key_pairs_disk'))->get($this->id.'.pub'))->replace("\n", '')->toString(),
            'public_key_path' => $storageDisk->path($this->id.'.pub'),
            'private_key_path' => $storageDisk->path((string) $this->id),
            'next_public_key_path' => $storageDisk->path($this->id.'.new.pub'),
            'next_private_key_path' => $storageDisk->path($this->id.'.new'),
            'previous_public_key_path' => $storageDisk->path($this->id.'.old.pub'),
        ];
    }

    public function deleteSshKeyFiles(): void
    {
        File::delete(array_values(Arr::except($this->sshKey(), 'public_key')));
    }

    public function checkConnection(): self
    {
        return app(CheckConnection::class)->check($this);
    }

    public function hostname(): string
    {
        return Str::of($this->name)->slug();
    }

    public function os(): OS
    {
        return new OS($this);
    }

    public function systemd(): Systemd
    {
        return new Systemd($this);
    }

    public function cron(): Cron
    {
        return new Cron($this);
    }

    public function security(): Security
    {
        return new Security($this);
    }

    public function aptRepositories(): AptRepositories
    {
        return new AptRepositories($this);
    }

    /**
     * @return array{password_authentication: array{enabled: bool, detected: ?bool, status: string}, root_login: array{enabled: bool, detected: ?bool, status: string}}
     */
    public function securityState(): array
    {
        $security = $this->feature_data['security'] ?? [];

        return [
            'password_authentication' => [
                'enabled' => $security['password_authentication']['enabled'] ?? true,
                'detected' => $security['password_authentication']['detected'] ?? null,
                'status' => $security['password_authentication']['status'] ?? SecurityControlStatus::DISABLED->value,
            ],
            'root_login' => [
                'enabled' => $security['root_login']['enabled'] ?? true,
                'detected' => $security['root_login']['detected'] ?? null,
                'status' => $security['root_login']['status'] ?? SecurityControlStatus::DISABLED->value,
            ],
        ];
    }

    /**
     * @return array{score: int, passed: int, total: int, checks: array<int, array{key: string, label: string, passed: bool}>}
     */
    public function securityScore(): array
    {
        $state = $this->securityState();
        $fail2ban = $this->fail2ban();
        $firewall = $this->firewall();
        $ready = SecurityControlStatus::READY->value;

        $checks = [
            ['key' => 'auto_update', 'label' => 'Automatic updates enabled', 'passed' => (bool) $this->auto_update],
            ['key' => 'firewall', 'label' => 'Firewall installed', 'passed' => $firewall instanceof Service && $firewall->status === ServiceStatus::READY],
            ['key' => 'fail2ban', 'label' => 'Fail2ban installed', 'passed' => $fail2ban instanceof Service && $fail2ban->status === ServiceStatus::READY],
            ['key' => 'password_auth', 'label' => 'Password authentication disabled', 'passed' => $state['password_authentication']['enabled'] === false && $state['password_authentication']['status'] === $ready],
        ];

        if ($this->getSshUser() !== 'root') {
            $checks[] = ['key' => 'root_login', 'label' => 'Root SSH login disabled', 'passed' => $state['root_login']['enabled'] === false && $state['root_login']['status'] === $ready];
        }

        $passed = count(array_filter($checks, fn (array $check): bool => $check['passed']));

        return [
            'score' => (int) round($passed / count($checks) * 100),
            'passed' => $passed,
            'total' => count($checks),
            'checks' => $checks,
        ];
    }

    /**
     * @throws SSHError
     */
    public function checkForUpdates(): void
    {
        [$token, $revision] = $this->withPackageUpdatesLock(function (): array {
            $stored = $this->feature_data['package_updates'] ?? [];
            $token = (int) ($stored['check_started'] ?? 0) + 1;
            $this->jsonUpdate('feature_data', 'package_updates', [...$stored, 'check_started' => $token]);

            return [$token, (int) ($this->feature_data['apt_repositories']['revision'] ?? 0)];
        });
        $result = $this->os()->availableUpdates();

        $this->withPackageUpdatesLock(fn () => $this->storeAvailableUpdates($result, $token, $revision));

        if (! $result['available']) {
            throw new AptSourcesUnreadable('apt could not read the repository configuration. Fix it on the Repositories page.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $expected
     */
    public static function sameCandidates(mixed $given, array $expected): bool
    {
        if (! is_array($given) || count($given) !== count($expected)) {
            return false;
        }

        foreach ($expected as $name => $candidate) {
            if (! array_key_exists($name, $given) || ! is_string($given[$name]) || $given[$name] !== $candidate) {
                return false;
            }
        }

        return true;
    }

    public function updateRunLock(): Lock
    {
        return Cache::lock("server:{$this->id}:update-run", (int) config('horizon.defaults.ssh.timeout', 3630));
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    public function updateSecurity(callable $mutate): void
    {
        $this->withPackageUpdatesLock(fn () => $this->jsonUpdate('feature_data', 'security', $mutate($this->feature_data['security'] ?? [])));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withPackageUpdatesLock(callable $callback, bool $refresh = true): mixed
    {
        return Cache::lock("server:{$this->id}:package-updates", 30)->block(10, function () use ($callback, $refresh): mixed {
            if ($refresh) {
                $this->refresh();
            }

            return $callback();
        });
    }

    /**
     * @param  array{updates: int, kernel: int, classified: bool, available: bool, packages: list<array{name: string, current: string, candidate: string, security: bool, kind: 'regular'|'held_back'|'kernel'}>, repositories: AptRepositoriesResult}  $result
     */
    private function storeAvailableUpdates(array $result, int $token, int $revision): void
    {
        if ((int) ($this->feature_data['package_updates']['checked'] ?? 0) >= $token) {
            return;
        }

        if (! $result['available']) {
            $this->jsonUpdate('feature_data', 'package_updates', [...$this->feature_data['package_updates'] ?? [], 'checked' => $token], false);
            $this->storeAptRepositories($result['repositories'], $revision);
            $this->save();

            return;
        }

        $this->updates = $result['updates'];
        $this->kernel_updates = $result['kernel'];
        $this->last_update_check = now();

        $stored = $this->feature_data['package_updates'] ?? [];
        $packages = collect($result['packages']);

        if (! $result['classified']) {
            $storedKinds = array_column($stored['packages'] ?? [], 'kind', 'name');
            $packages = $packages->map(fn (array $package): array => [
                ...$package,
                'kind' => $storedKinds[$package['name']] ?? ($package['kind'] === 'kernel' ? 'kernel' : 'regular'),
            ]);
        }

        $previous = array_column($stored['packages'] ?? [], 'candidate', 'name');
        $heldBack = $packages->where('kind', 'held_back')->pluck('candidate', 'name')->all();
        $kernel = $packages->where('kind', 'kernel')->pluck('candidate', 'name')->all();
        $awaiting = [...$heldBack, ...$kernel];
        $approved = array_values(array_filter(
            $stored['approved'] ?? [],
            fn (string $name): bool => isset($heldBack[$name]) && ($previous[$name] ?? null) === $heldBack[$name]
        ));
        $notified = array_intersect_key($stored['notified'] ?? [], $awaiting);
        $new = array_keys(array_filter($awaiting, fn (string $candidate, string $name): bool => ($notified[$name] ?? null) !== $candidate, ARRAY_FILTER_USE_BOTH));

        $this->jsonUpdate('feature_data', 'package_updates', [
            'packages' => $packages->values()->all(),
            'approved' => $approved,
            'ignored' => array_filter(
                $stored['ignored'] ?? [],
                fn (string $candidate, string $name): bool => $packages->contains(fn (array $package): bool => $package['name'] === $name && $package['kind'] === 'held_back' && $package['candidate'] === $candidate),
                ARRAY_FILTER_USE_BOTH
            ),
            'skipped' => array_filter(
                $stored['skipped'] ?? [],
                fn (array $entry, string $name): bool => ($awaiting[$name] ?? null) === $entry['candidate'],
                ARRAY_FILTER_USE_BOTH
            ),
            'kernel_approved' => ($stored['kernel_approved'] ?? false) && $kernel !== [] && self::sameCandidates(collect($stored['packages'] ?? [])->where('kind', 'kernel')->pluck('candidate', 'name')->all(), $kernel),
            'notified' => $notified,
            'check_started' => max((int) ($stored['check_started'] ?? 0), $token),
            'checked' => $token,
        ], false);
        $this->storeAptRepositories($result['repositories'], $revision);
        $this->save();

        if ($new === []) {
            return;
        }

        try {
            app(NotifyPackageUpdatesAwaiting::class)->notify($this, $new);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $this->jsonUpdate('feature_data', 'package_updates', [...$this->feature_data['package_updates'], 'notified' => $awaiting]);
    }

    /**
     * @param  AptRepositoriesResult  $result
     */
    private function storeAptRepositories(array $result, int $revision): void
    {
        $stored = $this->feature_data['apt_repositories'] ?? [];
        if ((int) ($stored['revision'] ?? 0) !== $revision) {
            return;
        }

        $stored = AptRepositories::apply($stored, $result);

        if (($stored['status'] ?? null) !== SecurityControlStatus::UPDATING->value) {
            $stored['status'] = SecurityControlStatus::READY->value;
            $stored['error'] = AptRepositories::notice($result) ?? (($stored['keep_error'] ?? false) ? ($stored['error'] ?? null) : null);
            $stored['keep_error'] = false;
        }

        $this->jsonUpdate('feature_data', 'apt_repositories', AptRepositories::holdRestore($stored), false);
    }

    public function nextAutoUpdateAt(): ?Carbon
    {
        $schedule = (string) $this->auto_update_schedule;

        if (! $this->auto_update || ! CronExpression::isValidExpression($schedule)) {
            return null;
        }

        return Carbon::instance((new CronExpression($schedule))->getNextRunDate(now(), 0, false, config('app.timezone')));
    }

    /**
     * @return list<array{name: string, current: string, candidate: string, security: bool, kind: string, approved: bool, ignored: bool, skipped_reason: string|null}>
     */
    public function packageUpdates(): array
    {
        $stored = $this->feature_data['package_updates'] ?? [];
        $approved = $stored['approved'] ?? [];
        $ignored = $stored['ignored'] ?? [];
        $skipped = $stored['skipped'] ?? [];

        return array_map(fn (array $package): array => [
            'name' => $package['name'],
            'current' => $package['current'],
            'candidate' => $package['candidate'],
            'security' => (bool) $package['security'],
            'kind' => $package['kind'],
            'approved' => in_array($package['name'], $approved, true),
            'ignored' => ($ignored[$package['name']] ?? null) === $package['candidate'],
            'skipped_reason' => ($skipped[$package['name']]['candidate'] ?? null) === $package['candidate'] ? $skipped[$package['name']]['reason'] : null,
        ], array_values($stored['packages'] ?? []));
    }

    public function kernelUpdatesApproved(): bool
    {
        return (bool) ($this->feature_data['package_updates']['kernel_approved'] ?? false);
    }

    /**
     * @throws Throwable
     */
    public function download(string $path, string $disk = 'tmp'): void
    {
        $this->ssh()->download(
            Storage::disk($disk)->path(basename($path)),
            $path
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function features(): array
    {
        $features = config('server.features', []);
        foreach ($features as $featureKey => $feature) {
            foreach ($feature['actions'] ?? [] as $actionKey => $action) {
                $handlerClass = $action['handler'] ?? null;
                if ($handlerClass && class_exists($handlerClass)) {
                    /** @var ActionInterface $handler */
                    $handler = new $handlerClass($this);
                    $action['active'] = $handler->active();
                    if (! isset($action['form']) || empty($action['form'])) {
                        $action['form'] = $handler->form()?->toArray() ?? [];
                    }
                }
                $features[$featureKey]['actions'][$actionKey] = $action;
            }
        }

        return $features;
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, config('server.features', []));
    }

    /**
     * @param  list<string>  $installed
     */
    public function forgetInstalledUpdates(array $installed): void
    {
        $this->withPackageUpdatesLock(function () use ($installed): void {
            $stored = $this->feature_data['package_updates'] ?? [];
            $packages = collect($stored['packages'] ?? [])
                ->reject(fn (array $package): bool => $package['kind'] === 'regular' || in_array($package['name'], $installed, true))
                ->values();
            $heldBack = $packages->where('kind', 'held_back')->pluck('name')->all();

            $this->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'packages' => $packages->all(),
                'approved' => array_values(array_intersect($stored['approved'] ?? [], $heldBack)),
                'kernel_approved' => ($stored['kernel_approved'] ?? false) && $packages->contains('kind', 'kernel'),
                'checked' => (int) ($stored['check_started'] ?? 0),
            ]), false);
            $this->updates = count($heldBack);
            $this->kernel_updates = $packages->where('kind', 'kernel')->count();
            $this->save();
        });
    }

    /**
     * @param  array<string, string>  $skipped
     * @param  array<string, string>  $candidates
     */
    public function recordSkippedUpdates(array $skipped, array $candidates): void
    {
        $entries = [];
        foreach (array_intersect_key($skipped, $candidates) as $name => $reason) {
            $entries[$name] = ['candidate' => $candidates[$name], 'reason' => $reason];
        }

        if ($entries === []) {
            return;
        }

        $this->withPackageUpdatesLock(function () use ($entries): void {
            $stored = $this->feature_data['package_updates'] ?? [];
            $this->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'skipped' => [...$stored['skipped'] ?? [], ...$entries],
            ]));
        });
    }

    /**
     * @return array{installable: int, awaiting_approval: int, kernel: int}
     */
    public function updateCounts(): array
    {
        $packages = collect($this->packageUpdates());
        $heldBack = $packages->where('kind', 'held_back');

        return [
            'installable' => $packages->isEmpty()
                ? (int) $this->updates
                : $packages->where('kind', 'regular')->count() + $heldBack->where('approved', true)->count(),
            'awaiting_approval' => $heldBack->where('approved', false)->where('ignored', false)->count(),
            'kernel' => (int) $this->kernel_updates,
        ];
    }

    /**
     * @return array<int, array{key: string, ...}>
     */
    public function getWarnings(): array
    {
        $warnings = [];

        ['installable' => $installable, 'awaiting_approval' => $awaitingApproval] = $this->updateCounts();

        if ($installable > 0) {
            $warnings[] = [
                'key' => 'updates_available',
                'count' => $installable,
            ];
        }

        if ($awaitingApproval > 0) {
            $warnings[] = [
                'key' => 'held_back_awaiting_approval',
                'count' => $awaitingApproval,
            ];
        }

        if ($this->kernel_updates > 0) {
            $warnings[] = [
                'key' => 'kernel_update_available',
                'count' => $this->kernel_updates,
                'approved' => $this->kernelUpdatesApproved(),
            ];
        }

        $repositoryProblems = AptSources::problemCount($this->feature_data['apt_repositories'] ?? [], $this->os);

        if ($repositoryProblems > 0) {
            $warnings[] = [
                'key' => 'repository_problems',
                'count' => $repositoryProblems,
            ];
        }

        $latestMetric = $this->relationLoaded('latestMetric')
            ? $this->latestMetric
            : $this->latestMetric()->first();

        if ($latestMetric?->reboot_required) {
            $warnings[] = ['key' => 'reboot_required'];
        }

        return $warnings;
    }
}
