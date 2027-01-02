<?php

use App\Actions\Dashboard\GetDashboardOverview;
use App\Actions\Dashboard\GetFleetResources;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\SiteStatus;
use App\Enums\UserRole;
use App\Facades\SSH;
use App\Models\Deployment;
use App\Models\HostedDomain;
use App\Models\Metric;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Site;
use App\Models\Ssl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2027-01-10 12:00:00');
    SSH::fake();
});

/**
 * @return array<string, mixed>
 */
function vitoPestFeatureDashboardTestOverview(Project $project): array
{
    Cache::flush();

    return app(GetDashboardOverview::class)->get($project);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function vitoPestFeatureDashboardTestMetric(Server $server, Carbon $at, array $attributes = []): Metric
{
    return Metric::factory()->create([
        'server_id' => $server->id,
        'load' => 0.5,
        'cpu_usage_percent' => 20,
        'memory_total' => 1000,
        'memory_used' => 500,
        'disk_total' => 100000,
        'disk_used' => 40000,
        'disk_free' => 60000,
        'reboot_required' => false,
        'created_at' => $at,
        'updated_at' => $at,
        ...$attributes,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $packages
 */
function vitoPestFeatureDashboardTestPackages(Server $server, array $packages): void
{
    $server->update(['last_update_check' => now()->subHours(3)]);
    $server->jsonUpdate('feature_data', 'package_updates', [
        'packages' => array_map(fn (array $package): array => ['current' => '1', 'candidate' => '2', 'security' => false, 'kind' => 'regular', ...$package], $packages),
    ]);
}

function vitoPestFeatureDashboardTestKey(Server $server, int $expiresInHours): void
{
    $keyring = '/usr/share/keyrings/sury-php-archive-keyring.gpg';
    $server->jsonUpdate('feature_data', 'apt_repositories', [
        'checked_at' => now()->subHour()->toIso8601String(),
        'codename' => 'jammy',
        'repositories' => [[
            'file' => '/etc/apt/sources.list.d/php.list',
            'enabled' => true,
            'types' => ['deb'],
            'uris' => ['https://packages.sury.org/php/'],
            'suites' => ['jammy'],
            'components' => ['main'],
            'signed_by' => $keyring,
            'errors' => [],
        ]],
        'keys' => [$keyring => [
            'status' => 'ok',
            'fingerprints' => ['15058500A0235D97F5D10063B188E2B695BD4743'],
            'expires_at' => now()->addHours($expiresInHours)->toIso8601String(),
        ]],
    ]);
}

function vitoPestFeatureDashboardTestCertificate(Site $site, string $domain, Carbon $expiresAt): Ssl
{
    $ssl = Ssl::factory()->create([
        'site_id' => $site->id,
        'type' => 'letsencrypt',
        'domains' => [$domain],
        'expires_at' => $expiresAt,
    ]);
    HostedDomain::factory()->create(['site_id' => $site->id, 'domain' => $domain, 'ssl_id' => $ssl->id]);

    return $ssl;
}

function vitoPestFeatureDashboardTestServerCertificate(Server $server, Carbon $expiresAt): Ssl
{
    return Ssl::factory()->create([
        'site_id' => null,
        'server_id' => $server->id,
        'type' => 'custom',
        'domains' => ['wild.example.com'],
        'expires_at' => $expiresAt,
    ]);
}

function vitoPestFeatureDashboardTestAgent(Server $server, Carbon $updatedAt, ServiceStatus $status = ServiceStatus::READY): Service
{
    return Service::factory()->vitoAgent()->create([
        'server_id' => $server->id,
        'status' => $status,
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ]);
}

function vitoPestFeatureDashboardTestUnhealthyServer(Project $project, string $name): Server
{
    $server = Server::factory()->create(['project_id' => $project->id, 'name' => $name]);
    vitoPestFeatureDashboardTestMetric($server, now()->subMinutes(30));
    vitoPestFeatureDashboardTestMetric($server, now()->subMinutes(5), ['disk_used' => 92800, 'disk_free' => 7200, 'reboot_required' => true]);
    vitoPestFeatureDashboardTestPackages($server, [
        ['name' => 'curl', 'security' => true],
        ['name' => 'openssl', 'security' => true],
        ['name' => 'nano'],
        ['name' => 'libfoo', 'kind' => 'held_back'],
    ]);
    vitoPestFeatureDashboardTestKey($server, 9 * 24 + 1);
    Service::factory()->create([
        'server_id' => $server->id,
        'type' => 'process_manager',
        'name' => 'supervisor',
        'status' => ServiceStatus::STOPPED,
    ]);
    Service::factory()->create(['server_id' => $server->id]);
    $site = Site::factory()->create(['server_id' => $server->id, 'domain' => "{$name}.test"]);
    Deployment::factory()->create([
        'site_id' => $site->id,
        'status' => DeploymentStatus::FAILED,
        'commit_data' => ['message' => "Fix login\n\nDetails"],
    ]);
    vitoPestFeatureDashboardTestCertificate($site, "{$name}.test", now()->addDays(6));
    vitoPestFeatureDashboardTestServerCertificate($server, now()->addDays(5));

    return $server;
}

test('a guest is sent to login without a redirect loop', function (): void {
    $this->get('/')->assertRedirect(route('login'));
    $this->get('/servers')->assertRedirect(url('/'));
});

test('every project role sees the dashboard with deferred data', function (UserRole $role): void {
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => $role]);

    $this->actingAs($this->user)
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard/index')
            ->where('range', '24h')
            ->where('project_id', $this->server->project_id)
            ->where('inventory.servers.0.name', $this->server->name)
            ->where('inventory.site_count', 1)
            ->missing('overview')
            ->missing('resources')
            ->missing('sparklines')
            ->loadDeferredProps('default', fn (AssertableInertia $page) => $page
                ->where('overview.project_id', $this->server->project_id)
                ->where('overview.servers.0.name', $this->server->name)
                ->where('overview.site_counts.total', 1))
            ->loadDeferredProps('resources', fn (AssertableInertia $page) => $page
                ->where('resources.range', '24h')
                ->has('resources.points', 48)
                ->where('resources.project_id', $this->server->project_id)
                ->where('sparklines.project_id', $this->server->project_id)
                ->has('sparklines.servers')));

    SSH::assertNotExecutedContains('');
})->with([UserRole::OWNER, UserRole::ADMIN, UserRole::USER]);

test('the range comes from the query string and falls back to 24 hours', function (string $query, string $range): void {
    $this->actingAs($this->user)
        ->get('/?'.$query)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('range', $range));
})->with([
    ['range=7d', '7d'],
    ['range=90d', '24h'],
    ['range[]=7d', '24h'],
]);

test('a cold visit lists servers and sites at once', function (): void {
    $this->server->update(['name' => 'web-01']);
    $down = Server::factory()->create(['project_id' => $this->server->project_id, 'name' => 'app-01', 'status' => ServerStatus::DISCONNECTED]);
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'a.test']);

    $this->actingAs($this->user)
        ->get('/')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('overview')
            ->where('inventory', [
                'servers' => [
                    ['id' => $down->id, 'name' => 'app-01', 'ip' => $down->ip, 'os' => 'Ubuntu 22.04', 'sites_count' => 0, 'badges' => [['tone' => 'danger', 'label' => 'Disconnected']]],
                    ['id' => $this->server->id, 'name' => 'web-01', 'ip' => $this->server->ip, 'os' => 'Ubuntu 22.04', 'sites_count' => 2, 'badges' => []],
                ],
                'sites' => [[
                    'server_id' => $this->server->id,
                    'server' => 'web-01',
                    'sites' => [
                        ['id' => $other->id, 'domain' => 'a.test', 'noted' => false],
                        ['id' => $this->site->id, 'domain' => 'vito.test', 'noted' => false],
                    ],
                ]],
                'site_count' => 2,
            ]));
});

test('a warm visit sends the overview in the first response', function (): void {
    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    $this->actingAs($this->user)
        ->get('/')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('overview.generated_at', $overview['generated_at'])
            ->where('overview.project_id', $this->server->project_id)
            ->missing('resources')
            ->loadDeferredProps('resources', fn (AssertableInertia $page) => $page->has('resources')->has('sparklines')));
});

test('a cached overview is dropped when servers or sites change', function (Closure $change, array $servers, int $sites): void {
    $this->server->update(['name' => 'web-01']);
    vitoPestFeatureDashboardTestOverview($this->server->project);
    $change($this->server);

    $this->actingAs($this->user)
        ->get('/')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('overview')
            ->where('inventory.servers', fn ($rows): bool => collect($rows)->pluck('name')->all() === $servers)
            ->where('inventory.site_count', $sites)
            ->loadDeferredProps('default', fn (AssertableInertia $page) => $page
                ->where('overview.servers', fn ($rows): bool => collect($rows)->pluck('name')->all() === $servers)
                ->where('overview.site_counts.total', $sites)));
})->with([
    'added server' => [fn (Server $server) => Server::factory()->create(['project_id' => $server->project_id, 'name' => 'web-02']), ['web-01', 'web-02'], 1],
    'renamed server' => [fn (Server $server) => $server->update(['name' => 'renamed']), ['renamed'], 1],
    'added site' => [fn (Server $server) => Site::factory()->create(['server_id' => $server->id, 'domain' => 'new.test']), ['web-01'], 2],
]);

test('a deployment or a server status change keeps the cached overview', function (): void {
    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);
    $this->actingAs($this->user);
    $assertInline = fn () => $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('overview.generated_at', $overview['generated_at']));

    $deployment = Deployment::factory()->create(['site_id' => $this->site->id, 'status' => DeploymentStatus::DEPLOYING]);
    $assertInline();

    $deployment->update(['status' => DeploymentStatus::FAILED]);
    $assertInline();

    $this->server->update(['status' => ServerStatus::DISCONNECTED]);
    $assertInline();
});

test('the inventory and the overview list the same servers and sites', function (): void {
    $project = Project::factory()->create();
    vitoPestFeatureDashboardTestUnhealthyServer($project, 'web-02');
    $server = vitoPestFeatureDashboardTestUnhealthyServer($project, 'app-01');
    Site::factory()->create(['server_id' => $server->id, 'domain' => 'a.test']);

    $overview = vitoPestFeatureDashboardTestOverview($project);
    $inventory = app(GetDashboardOverview::class)->inventory($project);
    $servers = fn (array $payload): array => array_map(fn (array $row): array => [$row['id'], $row['name'], $row['sites_count']], $payload['servers']);
    $sites = fn (array $payload): array => array_map(fn (array $group): array => [$group['server_id'], $group['server'], array_column($group['sites'], 'domain', 'id')], $payload['sites']);

    expect($servers($inventory))->toBe($servers($overview))
        ->and($sites($inventory))->toBe($sites($overview))
        ->and($inventory['site_count'])->toBe($overview['site_counts']['total'])
        ->and(array_column($inventory['servers'], 'name'))->toBe(['app-01', 'web-02']);
});

test('a range switch reloads only the range and the charts', function (): void {
    $this->actingAs($this->user)
        ->get('/?range=7d')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->reloadOnly(['range', 'resources'], fn (AssertableInertia $page) => $page
                ->where('resources.range', '7d')
                ->missing('inventory')
                ->missing('overview')
                ->missing('sparklines')));
});

test('a deferred request after a project switch names the new project', function (): void {
    /** @var Project $project */
    $project = $this->user->projects()->create(['name' => 'Second']);
    $project->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);
    $server = Server::factory()->create(['project_id' => $project->id, 'name' => 'second-01']);

    $this->actingAs($this->user)
        ->get('/')
        ->assertInertia(function (AssertableInertia $page) use ($project, $server): void {
            $page->where('project_id', $this->server->project_id);
            $this->user->update(['current_project_id' => $project->id]);
            $this->user->unsetRelation('currentProject');

            $page->loadDeferredProps('default', fn (AssertableInertia $page) => $page
                ->where('project_id', $project->id)
                ->where('overview.project_id', $project->id)
                ->where('overview.servers', fn ($rows): bool => collect($rows)->pluck('id')->all() === [$server->id]));
        });
});

test('a healthy server needs no attention', function (): void {
    vitoPestFeatureDashboardTestMetric($this->server, now()->subMinute());

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([])
        ->and($overview['attention_counts'])->toBe(['critical' => 0, 'warning' => 0, 'servers' => 0])
        ->and($overview['server_counts'])->toBe(['critical' => 0, 'warning' => 0, 'healthy' => 1])
        ->and($overview['certificates_expiring'])->toBe(0)
        ->and($overview['current'])->toBe(['cpu' => 20.0, 'memory' => 50.0, 'disk' => 40.0])
        ->and($overview['servers'][0])->toMatchArray([
            'os' => 'Ubuntu 22.04',
            'tone' => 'success',
            'sites_count' => 1,
            'badges' => [['tone' => 'success', 'label' => 'Healthy']],
        ]);
});

test('every attention type is listed critical first', function (): void {
    $project = Project::factory()->create();
    $server = vitoPestFeatureDashboardTestUnhealthyServer($project, 'app-01');
    $site = $server->sites()->sole();

    $overview = vitoPestFeatureDashboardTestOverview($project);

    expect(array_map(fn (array $item): array => [$item['tone'], $item['title'], $item['detail'], $item['href']], $overview['attention']))->toBe([
        ['danger', 'Disk almost full', 'Disk usage is at 93% on / — 7.0 GB free', "/servers/{$server->id}/monitoring"],
        ['danger', 'Service stopped', 'Supervisor is not running', "/servers/{$server->id}/services"],
        ['danger', 'Deployment failed', 'app-01.test — Fix login', "/servers/{$server->id}/sites/{$site->id}"],
        ['warning', 'Security updates pending', '2 security updates are waiting to be installed', "/servers/{$server->id}/security/updates"],
        ['warning', 'Reboot required', 'A kernel or critical package update needs a restart', "/servers/{$server->id}"],
        ['warning', 'Repository key expiring', 'Signing key for https://packages.sury.org/php/ expires in 9 days', "/servers/{$server->id}/security/repositories"],
        ['warning', 'Certificate expiring', 'Server certificate for wild.example.com: recorded expiry is in 5 days', "/servers/{$server->id}/ssl"],
        ['warning', 'Certificate expiring', 'app-01.test certificate expires in 6 days', "/servers/{$server->id}/sites/{$site->id}/domains"],
        ['warning', 'Packages held back', '1 package needs approval before it can be upgraded', "/servers/{$server->id}/security/updates"],
    ])
        ->and($overview['attention_counts'])->toBe(['critical' => 3, 'warning' => 6, 'servers' => 1])
        ->and($overview['attention'][0])->not->toHaveKey('server_id')
        ->and($overview['updates'])->toBe(['pending' => 3, 'security' => 2, 'kernel' => 0, 'unchecked' => 0, 'reboot_required' => 1])
        ->and($overview['certificates_expiring'])->toBe(2)
        ->and($overview['servers'][0]['tone'])->toBe('danger')
        ->and(array_column($overview['servers'][0]['badges'], 'label'))->toBe([
            'Disk 93%', 'Supervisor stopped', 'Reboot required', '2 security updates', 'Repo key',
        ]);
});

test('an expired signing key says so', function (): void {
    vitoPestFeatureDashboardTestKey($this->server, -48);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'][0]['detail'])->toBe('Signing key for https://packages.sury.org/php/ has expired')
        ->and($overview['servers'][0]['tone'])->toBe('warning');
});

test('a finished deployment clears an earlier failure', function (): void {
    Deployment::factory()->create(['site_id' => $this->site->id, 'status' => DeploymentStatus::FAILED]);
    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['site_counts']['failed_deployments'])->toBe(1);

    Deployment::factory()->create(['site_id' => $this->site->id, 'status' => DeploymentStatus::FINISHED]);
    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([])
        ->and($overview['site_counts'])->toMatchArray(['failed_deployments' => 0, 'healthy' => 1]);
});

test('disabled services are ignored', function (): void {
    $this->server->services()->where('name', 'redis')->update(['status' => ServiceStatus::DISABLED]);

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'])->toBe([]);
});

test('a service that failed to install is critical', function (): void {
    $service = $this->server->services()->where('name', 'redis')->sole();
    $service->update(['status' => ServiceStatus::INSTALLATION_FAILED]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toHaveCount(1)
        ->and($overview['attention'][0])->toMatchArray([
            'tone' => 'danger',
            'title' => 'Service installation failed',
            'detail' => 'Redis could not be installed',
            'at' => $service->updated_at->toIso8601String(),
            'href' => "/servers/{$this->server->id}/services",
        ])
        ->and($overview['servers'][0]['tone'])->toBe('danger')
        ->and($overview['servers'][0]['badges'])->toBe([['tone' => 'danger', 'label' => 'Redis not installed']]);
});

test('server status sets the tone without adding attention', function (ServerStatus $status, string $tone, string $badge, array $counts): void {
    $this->server->update(['status' => $status]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([])
        ->and($overview['server_counts'])->toBe($counts)
        ->and($overview['servers'][0]['tone'])->toBe($tone)
        ->and($overview['servers'][0]['badges'])->toBe([['tone' => $tone, 'label' => $badge]]);
})->with([
    [ServerStatus::DISCONNECTED, 'danger', 'Disconnected', ['critical' => 1, 'warning' => 0, 'healthy' => 0]],
    [ServerStatus::INSTALLATION_FAILED, 'danger', 'Installation failed', ['critical' => 1, 'warning' => 0, 'healthy' => 0]],
    [ServerStatus::INSTALLING, 'info', 'Installing', ['critical' => 0, 'warning' => 0, 'healthy' => 0]],
]);

test('stale and missing metrics are null and left out of the averages', function (): void {
    vitoPestFeatureDashboardTestMetric($this->server, now()->subMinutes(5));
    $stale = Server::factory()->create(['project_id' => $this->server->project_id, 'name' => 'zz-stale']);
    vitoPestFeatureDashboardTestMetric($stale, now()->subMinutes(20), ['cpu_usage_percent' => 90, 'disk_used' => 95000, 'reboot_required' => true]);
    Server::factory()->create(['project_id' => $this->server->project_id, 'name' => 'zzz-none']);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);
    $servers = collect($overview['servers'])->keyBy('name');
    $empty = ['cpu' => null, 'memory' => null, 'disk' => null, 'load' => null];

    expect($overview['current'])->toBe(['cpu' => 20.0, 'memory' => 50.0, 'disk' => 40.0])
        ->and($servers['zz-stale'])->toMatchArray($empty)
        ->and($servers['zzz-none'])->toMatchArray($empty)
        ->and(array_column($overview['attention'], 'title'))->toBe(['Reboot required']);
});

test('a monitored server without recent readings is not reporting', function (string $service): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(30))->update(['name' => $service, 'updated_at' => now()->subDays(30)]);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3), ['disk_used' => 95000]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([[
        'key' => "not-reporting-{$this->server->id}",
        'tone' => 'warning',
        'title' => 'Not reporting',
        'detail' => 'No reading in the last 15 minutes',
        'server' => $this->server->name,
        'at' => now()->subHours(3)->toIso8601String(),
        'at_is_minimum' => false,
        'href' => "/servers/{$this->server->id}/monitoring",
    ]])
        ->and($overview['attention_counts'])->toBe(['critical' => 0, 'warning' => 1, 'servers' => 1])
        ->and($overview['server_counts'])->toBe(['critical' => 0, 'warning' => 1, 'healthy' => 0])
        ->and($overview['servers'][0]['tone'])->toBe('warning')
        ->and($overview['servers'][0]['badges'])->toBe([['tone' => 'warning', 'label' => 'Not reporting']]);
})->with(['vito-agent', 'remote-monitor']);

test('a monitored server that never reported is not reporting', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subMinutes(16));

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toHaveCount(1)
        ->and($overview['attention'][0])->toMatchArray([
            'title' => 'Not reporting',
            'detail' => 'No readings stored',
            'at' => now()->subMinutes(16)->toIso8601String(),
        ]);
});

test('a server stops reporting at exactly 15 minutes', function (bool $hasMetric, int $seconds, bool $flagged): void {
    vitoPestFeatureDashboardTestAgent($this->server, $hasMetric ? now()->subDays(30) : now()->subSeconds($seconds));
    if ($hasMetric) {
        vitoPestFeatureDashboardTestMetric($this->server, now()->subSeconds($seconds));
    }

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);
    $hasFigures = $hasMetric && ! $flagged;

    expect(array_column($overview['attention'], 'title'))->toBe($flagged ? ['Not reporting'] : [])
        ->and($overview['servers'][0]['cpu'])->toBe($hasFigures ? 20.0 : null)
        ->and($overview['servers'][0]['disk'])->toBe($hasFigures ? 40.0 : null);
})->with([
    'reading at 15:00' => [true, 900, true],
    'reading at 14:59' => [true, 899, false],
    'installed at 15:00' => [false, 900, true],
    'installed at 14:59' => [false, 899, false],
]);

test('a server that should not be reporting is not flagged', function (ServerStatus $status, ?ServiceStatus $agent): void {
    $this->server->update(['status' => $status]);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3));
    if ($agent !== null) {
        vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(30), $agent);
    }

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([])
        ->and(array_column($overview['servers'][0]['badges'], 'label'))->not->toContain('Not reporting');
})->with([
    'no monitoring service' => [ServerStatus::READY, null],
    'disabled service' => [ServerStatus::READY, ServiceStatus::DISABLED],
    'disconnected' => [ServerStatus::DISCONNECTED, ServiceStatus::READY],
    'installing' => [ServerStatus::INSTALLING, ServiceStatus::READY],
    'installation failed' => [ServerStatus::INSTALLATION_FAILED, ServiceStatus::READY],
    'updating' => [ServerStatus::UPDATING, ServiceStatus::READY],
]);

test('a monitoring service that does not feed the metrics table is not flagged', function (): void {
    Service::factory()->vitoAgent()->create([
        'server_id' => $this->server->id,
        'name' => 'plugin-monitor',
        'created_at' => now()->subDays(30),
        'updated_at' => now()->subDays(30),
    ]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['attention'])->toBe([])
        ->and($overview['servers'][0]['tone'])->toBe('success');
});

test('a stopped agent is listed once', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDay(), ServiceStatus::STOPPED);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3));

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect(array_column($overview['attention'], 'title'))->toBe(['Service stopped'])
        ->and($overview['servers'][0]['tone'])->toBe('danger');
});

test('not reporting comes after critical problems and before other warnings', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(30));
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3));
    vitoPestFeatureDashboardTestPackages($this->server, [['name' => 'curl', 'security' => true]]);
    $this->server->services()->where('name', 'redis')->update(['status' => ServiceStatus::STOPPED]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect(array_column($overview['attention'], 'title'))->toBe(['Service stopped', 'Not reporting', 'Security updates pending'])
        ->and($overview['servers'][0]['tone'])->toBe('danger');
});

test('a recent change to the monitoring service does not hide an old reading', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subMinute());
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3));

    expect(array_column(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'], 'title'))->toBe(['Not reporting']);
});

test('an unready server or site only emits links that open', function (ServerStatus $serverStatus, SiteStatus $siteStatus): void {
    $project = $this->server->project;
    $server = vitoPestFeatureDashboardTestUnhealthyServer($project, 'app-01');
    $server->update(['status' => $serverStatus]);
    $server->sites()->update(['status' => $siteStatus]);

    $links = collect(vitoPestFeatureDashboardTestOverview($project)['attention'])->pluck('href');

    expect($links)->toHaveCount(9);
    $this->actingAs($this->user);
    $links->unique()->each(fn (string $href) => $this->get($href)->assertOk());
})->with([
    'disconnected server' => [ServerStatus::DISCONNECTED, SiteStatus::READY],
    'installing site' => [ServerStatus::READY, SiteStatus::INSTALLING],
    'failed site' => [ServerStatus::READY, SiteStatus::INSTALLATION_FAILED],
    'everything ready' => [ServerStatus::READY, SiteStatus::READY],
]);

test('disk and reboot age start at the first reading after the last clear one', function (): void {
    $bad = ['disk_used' => 95000, 'reboot_required' => true];
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(3), $bad);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(2));
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(5), $bad);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subMinute(), $bad);

    foreach (vitoPestFeatureDashboardTestOverview($this->server->project)['attention'] as $item) {
        expect($item)->toMatchArray(['at' => now()->subHours(5)->toIso8601String(), 'at_is_minimum' => false]);
    }
});

test('disk and reboot age are a minimum when the window has no clear reading', function (): void {
    $bad = ['disk_used' => 95000, 'reboot_required' => true];
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(9));
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(6), $bad);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subMinute(), $bad);

    $attention = vitoPestFeatureDashboardTestOverview($this->server->project)['attention'];

    expect($attention)->toHaveCount(2);
    foreach ($attention as $item) {
        expect($item)->toMatchArray(['at' => now()->subDays(6)->toIso8601String(), 'at_is_minimum' => true]);
    }
});

test('a server bad for just over seven days keeps its first reading', function (): void {
    $bad = ['disk_used' => 95000, 'reboot_required' => true];
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(7)->subMinutes(5), $bad);
    vitoPestFeatureDashboardTestMetric($this->server, now()->subMinute(), $bad);

    $attention = vitoPestFeatureDashboardTestOverview($this->server->project)['attention'];

    expect($attention)->toHaveCount(2);
    foreach ($attention as $item) {
        expect($item)->toMatchArray(['at' => now()->subDays(7)->subMinutes(5)->toIso8601String(), 'at_is_minimum' => true]);
    }
});

test('reboot age is blank when the latest reading is older than the window', function (): void {
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(8), ['reboot_required' => true]);

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'][0])
        ->toMatchArray(['title' => 'Reboot required', 'at' => null, 'at_is_minimum' => false]);
});

test('certificates are listed most urgent first', function (): void {
    foreach (['soon.test' => 3, 'late.test' => 13, 'expired.test' => -2, 'long-expired.test' => -20] as $domain => $days) {
        vitoPestFeatureDashboardTestCertificate($this->site, $domain, now()->addDays($days));
    }

    expect(array_column(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'], 'detail'))->toBe([
        'long-expired.test certificate expired 20 days ago',
        'expired.test certificate expired 2 days ago',
        'soon.test certificate expires in 3 days',
        'late.test certificate expires in 13 days',
    ]);
});

test('a site that failed to install is listed once after failed deployments', function (): void {
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'other.test']);
    foreach ([$this->site, $other] as $site) {
        Deployment::factory()->create(['site_id' => $site->id, 'status' => DeploymentStatus::FAILED, 'commit_data' => []]);
    }
    Site::query()->whereKey($this->site->id)->update(['status' => SiteStatus::INSTALLATION_FAILED, 'updated_at' => now()->subHours(2)]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect(array_column($overview['attention'], 'title'))->toBe(['Deployment failed', 'Site installation failed'])
        ->and($overview['attention'][0]['detail'])->toBe('other.test')
        ->and($overview['attention'][1])->toMatchArray([
            'tone' => 'danger',
            'detail' => 'vito.test could not be installed',
            'server' => $this->server->name,
            'at' => now()->subHours(2)->toIso8601String(),
            'href' => "/servers/{$this->server->id}/sites/{$this->site->id}",
        ])
        ->and($overview['servers'][0]['tone'])->toBe('success')
        ->and($overview['site_counts'])->toBe(['total' => 2, 'healthy' => 0, 'warning' => 0, 'error' => 2, 'deploying' => 0, 'failed_deployments' => 1])
        ->and(array_column($overview['sites'][0]['sites'], 'note', 'domain'))->toBe(['other.test' => 'Deployment failed', 'vito.test' => 'Installation failed']);
});

test('repository keys are listed most urgent first across servers', function (): void {
    foreach (['later' => [20 * 24 + 1, 1], 'long-expired' => [-240, 3], 'soon' => [3 * 24 + 1, 2], 'expired' => [-48, 4]] as $name => [$hours, $checked]) {
        $server = Server::factory()->create(['project_id' => $this->server->project_id, 'name' => $name]);
        vitoPestFeatureDashboardTestKey($server, $hours);
        $server->jsonUpdate('feature_data', 'apt_repositories', [...$server->feature_data['apt_repositories'], 'checked_at' => now()->subHours($checked)->toIso8601String()]);
    }
    $unknown = Server::factory()->create(['project_id' => $this->server->project_id, 'name' => 'expired-unknown']);
    vitoPestFeatureDashboardTestKey($unknown, 24);
    $stored = $unknown->feature_data['apt_repositories'];
    $stored['repositories'][0]['key_error'] = 'expired';
    $unknown->jsonUpdate('feature_data', 'apt_repositories', [...$stored, 'keys' => []]);

    $attention = vitoPestFeatureDashboardTestOverview($this->server->project)['attention'];

    expect(array_column($attention, 'server'))->toBe(['long-expired', 'expired', 'expired-unknown', 'soon', 'later'])
        ->and($attention[0]['at'])->toBe(now()->subHours(3)->toIso8601String());
});

test('servers that were never checked for updates are counted when a check could run', function (): void {
    vitoPestFeatureDashboardTestPackages($this->server, [['name' => 'nano']]);
    foreach ([ServerStatus::READY, ServerStatus::UPDATING, ServerStatus::DISCONNECTED, ServerStatus::INSTALLING, ServerStatus::INSTALLATION_FAILED] as $status) {
        Server::factory()->create(['project_id' => $this->server->project_id, 'status' => $status]);
    }

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['updates'])->toMatchArray(['pending' => 1, 'unchecked' => 2]);
});

test('a server says whether its updates were ever checked', function (): void {
    $row = fn (): array => vitoPestFeatureDashboardTestOverview($this->server->project)['servers'][0];

    expect($row())->toMatchArray(['updates' => 0, 'updates_checked' => false, 'tone' => 'success']);

    vitoPestFeatureDashboardTestPackages($this->server, []);

    expect($row())->toMatchArray(['updates' => 0, 'updates_checked' => true]);
});

test('resetting the metrics gives the server 15 minutes to report again', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(90));
    vitoPestFeatureDashboardTestMetric($this->server, now()->subHours(3));

    $this->actingAs($this->user)
        ->delete(route('monitoring.destroy', $this->server))
        ->assertSessionDoesntHaveErrors();

    expect($this->server->metrics()->exists())->toBeFalse()
        ->and(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'])->toBe([]);

    $resetAt = now();
    Carbon::setTestNow($resetAt->copy()->addMinutes(15));

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'])->toHaveCount(1)
        ->and(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'][0])
        ->toMatchArray(['title' => 'Not reporting', 'detail' => 'No readings stored', 'at' => $resetAt->toIso8601String()]);
});

test('resetting the metrics keeps the age of a stopped agent', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(2), ServiceStatus::STOPPED);

    $this->actingAs($this->user)->delete(route('monitoring.destroy', $this->server));

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'][0])
        ->toMatchArray(['title' => 'Service stopped', 'at' => now()->subDays(2)->toIso8601String()]);
});

test('pruning old metrics keeps a silent server flagged', function (): void {
    vitoPestFeatureDashboardTestAgent($this->server, now()->subDays(90));
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(30));

    $this->artisan('metrics:delete-older-metrics');

    expect($this->server->metrics()->exists())->toBeFalse()
        ->and(vitoPestFeatureDashboardTestOverview($this->server->project)['attention'][0])
        ->toMatchArray(['title' => 'Not reporting', 'at' => now()->subDays(90)->toIso8601String()]);
});

test('a certificate shared by two domains counts once', function (): void {
    $ssl = vitoPestFeatureDashboardTestCertificate($this->site, 'vito.test', now()->subDays(2));
    HostedDomain::factory()->create(['site_id' => $this->site->id, 'domain' => 'www.vito.test', 'ssl_id' => $ssl->id]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['certificates_expiring'])->toBe(1)
        ->and(array_column($overview['attention'], 'detail'))->toBe(['vito.test certificate expired 2 days ago'])
        ->and($overview['attention'][0]['at'])->toBe(now()->subDays(16)->toIso8601String())
        ->and($overview['sites'][0]['sites'][0])->toMatchArray(['tone' => 'warning', 'note' => 'Certificate expired 2 days ago']);
});

test('a server certificate used by a site counts once with the recorded expiry wording', function (): void {
    $ssl = vitoPestFeatureDashboardTestServerCertificate($this->server, now()->subDays(2));
    HostedDomain::factory()->create(['site_id' => $this->site->id, 'domain' => 'a.example.com', 'ssl_id' => $ssl->id]);

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['certificates_expiring'])->toBe(1)
        ->and($overview['attention'])->toHaveCount(1)
        ->and($overview['attention'][0])->toMatchArray([
            'detail' => 'Server certificate for wild.example.com: recorded expiry was 2 days ago',
            'href' => "/servers/{$this->server->id}/ssl",
        ])
        ->and($overview['site_counts']['warning'])->toBe(1);
});

test('a certificate outside the 14 day window is not expiring', function (): void {
    vitoPestFeatureDashboardTestCertificate($this->site, 'vito.test', now()->addDays(15));
    vitoPestFeatureDashboardTestServerCertificate($this->server, now()->addDays(15));

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);

    expect($overview['certificates_expiring'])->toBe(0)
        ->and($overview['attention'])->toBe([]);
});

test('site tone follows error, deploying, warning, healthy', function (?DeploymentStatus $deployment, SiteStatus $status, string $tone, ?string $note, int $expiresInDays = 6): void {
    vitoPestFeatureDashboardTestCertificate($this->site, 'vito.test', now()->addDays($expiresInDays));
    $this->site->update(['status' => $status]);
    if ($deployment) {
        Deployment::factory()->create(['site_id' => $this->site->id, 'status' => $deployment, 'created_at' => now()->subMinutes(2)]);
    }

    expect(vitoPestFeatureDashboardTestOverview($this->server->project)['sites'][0]['sites'][0])
        ->toBe(['id' => $this->site->id, 'domain' => 'vito.test', 'tone' => $tone, 'note' => $note])
        ->and(app(GetDashboardOverview::class)->inventory($this->server->project)['sites'][0]['sites'][0])
        ->toBe(['id' => $this->site->id, 'domain' => 'vito.test', 'noted' => $note !== null]);
})->with([
    [DeploymentStatus::FAILED, SiteStatus::INSTALLING, 'danger', 'Deployment failed'],
    [DeploymentStatus::FAILED, SiteStatus::INSTALLATION_FAILED, 'danger', 'Installation failed'],
    [DeploymentStatus::DEPLOYING, SiteStatus::INSTALLATION_FAILED, 'danger', 'Installation failed'],
    [DeploymentStatus::DEPLOYING, SiteStatus::READY, 'info', 'Deploying · started 2 minutes ago'],
    [null, SiteStatus::INSTALLING, 'info', 'Installing'],
    [null, SiteStatus::DELETING, 'info', 'Deleting'],
    [DeploymentStatus::FINISHED, SiteStatus::READY, 'warning', 'Certificate expires in 6 days'],
    [DeploymentStatus::FINISHED, SiteStatus::READY, 'success', null, 30],
]);

test('fleet averages weigh servers equally and name the peak server', function (): void {
    $busy = Server::factory()->create(['project_id' => $this->server->project_id, 'name' => 'busy']);
    foreach ([25, 20, 15] as $minutes) {
        vitoPestFeatureDashboardTestMetric($this->server, now()->subMinutes($minutes), ['cpu_usage_percent' => 10]);
    }
    vitoPestFeatureDashboardTestMetric($busy, now()->subMinutes(10), ['cpu_usage_percent' => 70, 'memory_total' => 0]);
    vitoPestFeatureDashboardTestMetric($busy, now(), ['cpu_usage_percent' => 90, 'memory_total' => 0]);
    vitoPestFeatureDashboardTestMetric($busy, now()->subDay(), ['cpu_usage_percent' => 30]);

    $fleet = app(GetFleetResources::class);
    $resources = $fleet->get($this->server->project, '24h');
    $sparklines = $fleet->sparklines($this->server->project);

    expect($resources)->not->toHaveKey('sparklines')
        ->and($resources['servers'])->toBe(2)
        ->and($resources['points'])->toHaveCount(48)
        ->and($resources['points'][47])->toBe(['at' => now()->subMinutes(30)->toIso8601String(), 'cpu' => 45.0, 'memory' => 50.0, 'disk' => 40.0])
        ->and($resources['points'][0]['cpu'])->toBe(30.0)
        ->and($resources['points'][20]['cpu'])->toBeNull()
        ->and($resources['peak']['cpu'])->toBe(['value' => 80.0, 'server' => 'busy'])
        ->and($sparklines[$busy->id])->toHaveCount(48)
        ->and($sparklines[$busy->id][47])->toBe(80.0)
        ->and($sparklines[$this->server->id][47])->toBe(10.0)
        ->and($sparklines[$this->server->id][0])->toBeNull();
});

test('the 7 day range uses three hour buckets and an unknown range falls back', function (): void {
    vitoPestFeatureDashboardTestMetric($this->server, now()->subDays(5));
    $fleet = app(GetFleetResources::class);

    expect($fleet->get($this->server->project, '7d')['points'])->toHaveCount(56)
        ->and($fleet->get($this->server->project, '7d')['servers'])->toBe(1)
        ->and($fleet->get($this->server->project, '24h')['peak']['cpu'])->toBeNull()
        ->and($fleet->get($this->server->project, '90d')['range'])->toBe('24h');
});

test('another project never appears', function (): void {
    $other = Project::factory()->create();
    $foreign = vitoPestFeatureDashboardTestUnhealthyServer($other, 'foreign-01');

    $overview = vitoPestFeatureDashboardTestOverview($this->server->project);
    $inventory = app(GetDashboardOverview::class)->inventory($this->server->project);
    $fleet = app(GetFleetResources::class);

    expect(array_column($overview['servers'], 'id'))->toBe([$this->server->id])
        ->and(array_column($inventory['servers'], 'id'))->toBe([$this->server->id])
        ->and($inventory['site_count'])->toBe(1)
        ->and(json_encode($inventory))->not->toContain('foreign-01')
        ->and($overview['site_counts']['total'])->toBe(1)
        ->and($overview['certificates_expiring'])->toBe(0)
        ->and(json_encode($overview))->not->toContain('foreign-01')
        ->and($fleet->get($this->server->project, '24h')['servers'])->toBe(0)
        ->and($fleet->sparklines($this->server->project))->not->toHaveKey($foreign->id);
});

test('the query count does not grow with the number of servers and a second call runs none', function (): void {
    $count = function (Project $project): int {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(GetDashboardOverview::class)->inventory($project);
        app(GetDashboardOverview::class)->get($project);
        app(GetFleetResources::class)->get($project, '24h');
        app(GetFleetResources::class)->sparklines($project);

        return count(DB::getQueryLog());
    };

    $stale = function (Project $project, string $name): void {
        $server = Server::factory()->create(['project_id' => $project->id, 'name' => $name]);
        vitoPestFeatureDashboardTestAgent($server, now()->subDays(30));
        foreach ([3, 4, 5] as $hours) {
            vitoPestFeatureDashboardTestMetric($server, now()->subHours($hours));
        }
    };

    $small = Project::factory()->create();
    vitoPestFeatureDashboardTestUnhealthyServer($small, 'small');
    $stale($small, 'small-stale');
    $large = Project::factory()->create();
    foreach (range(1, 6) as $number) {
        vitoPestFeatureDashboardTestUnhealthyServer($large, "large-{$number}");
        $stale($large, "large-stale-{$number}");
    }

    expect($count($small))->toBe($count($large));

    DB::flushQueryLog();
    app(GetDashboardOverview::class)->get($large);
    app(GetFleetResources::class)->get($large, '24h');
    app(GetFleetResources::class)->sparklines($large);

    expect(DB::getQueryLog())->toBe([]);
});

test('cached payloads hold only scalars and arrays', function (): void {
    $project = Project::factory()->create();
    vitoPestFeatureDashboardTestUnhealthyServer($project, 'app-01');

    foreach ([
        vitoPestFeatureDashboardTestOverview($project),
        app(GetFleetResources::class)->get($project, '24h'),
        app(GetFleetResources::class)->sparklines($project),
    ] as $payload) {
        expect(unserialize(serialize($payload), ['allowed_classes' => false]))->toBe($payload);
    }
});
