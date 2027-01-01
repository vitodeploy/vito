<?php

namespace Database\Seeders;

use App\Enums\ComponentStatus;
use App\Enums\DatabaseUserStatus;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentDeploymentStatus;
use App\Enums\HostedDomainType;
use App\Enums\IpAddressType;
use App\Enums\NetworkType;
use App\Enums\OperatingSystem;
use App\Enums\ScriptExecutionStatus;
use App\Enums\SecurityControlStatus;
use App\Enums\ServiceStatus;
use App\Enums\SslType;
use App\Facades\SSH;
use App\Models\Application;
use App\Models\BackupFile;
use App\Models\Command;
use App\Models\Component;
use App\Models\ComponentCapability;
use App\Models\CronJob;
use App\Models\DatabaseUser;
use App\Models\Deployment;
use App\Models\DNSProvider;
use App\Models\DNSRecord;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\EnvironmentDeployment;
use App\Models\EnvironmentVariable;
use App\Models\HostedDomain;
use App\Models\IsolatedUser;
use App\Models\Metric;
use App\Models\Network;
use App\Models\NetworkFirewallRule;
use App\Models\NetworkPeer;
use App\Models\NetworkServer;
use App\Models\NotificationChannel;
use App\Models\Project;
use App\Models\Redirect;
use App\Models\Script;
use App\Models\ScriptExecution;
use App\Models\Server;
use App\Models\ServerIpAddress;
use App\Models\ServerLog;
use App\Models\ServerProvider;
use App\Models\Service;
use App\Models\Site;
use App\Models\SourceControl;
use App\Models\Ssl;
use App\Models\StorageProvider;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workflow;
use App\SSH\OS\AptRepositories;
use App\WorkflowActions\General\Notify;
use App\WorkflowActions\General\RunCommand;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ScreenshotsSeeder extends Seeder
{
    public function run(): void
    {
        $this->guard();

        Http::fake();
        SSH::fake();
        fake()->seed(20260115);

        $this->call(DatabaseSeeder::class);

        /** @var User $user */
        $user = User::query()->where('email', 'demo@vitodeploy.com')->firstOrFail();
        /** @var Project $project */
        $project = $user->currentProject()->firstOrFail();
        /** @var Server $server */
        $server = $project->servers()->where('name', 'app-1')->firstOrFail();
        /** @var Site $site */
        $site = $server->sites()->firstOrFail();

        $project->update(['name' => 'Acme']);
        $this->pinServer($server, 'aws', '203.0.113.10', '10.0.0.10');
        $site->update([
            'domain' => 'acme.example.com',
            'path' => '/home/vito/acme.example.com',
            'source_control_id' => SourceControl::query()->where('profile', 'GitHub')->value('id'),
            'repository' => 'acme/app',
            'ssl_enabled' => true,
        ]);

        $this->extraServers($user, $project, [
            ['db-1', 'hetzner', '203.0.113.11', '10.0.0.11'],
            ['worker-1', 'digitalocean', '203.0.113.12', '10.0.0.12'],
            ['cache-1', 'vultr', '203.0.113.13', '10.0.0.13'],
        ]);
        $this->autoUpdates($project);
        $this->pinLogNames($project);
        $this->deployments($site);
        $this->metrics($server);
        $this->ownership($user, $project);
        $this->serverResources($server);
        $this->packageUpdates($server);
        $this->aptRepositories($server);
        $this->siteResources($server, $site);
        $this->projectResources($user, $project, $server);
        $this->network($project);
        $this->application($project, $server);
        $this->fleet($user, $project);

        File::put(
            storage_path(config('core.ssh_public_key_name')),
            'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQDexampleexampleexampleexampleexample vito@example.com'
        );
    }

    private function guard(): void
    {
        if (! app()->environment('screenshots')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== storage_path('screenshots.sqlite')) {
            throw new RuntimeException('ScreenshotsSeeder only runs in the screenshots environment against storage/screenshots.sqlite.');
        }
    }

    private function pinServer(Server $server, string $provider, string $ip, string $localIp): void
    {
        $server->update([
            'ip' => $ip,
            'local_ip' => $localIp,
            'provider' => $provider,
            'provider_id' => ServerProvider::query()->where('provider', $provider)->value('id'),
            'os' => OperatingSystem::UBUNTU24,
        ]);
    }

    /**
     * @param  list<array{string, string, string, string}>  $servers
     */
    private function extraServers(User $user, Project $project, array $servers): void
    {
        foreach ($servers as [$name, $provider, $ip, $localIp]) {
            /** @var Server $server */
            $server = Server::factory()->create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'name' => $name,
            ]);
            $this->pinServer($server, $provider, $ip, $localIp);
        }
    }

    private function pinLogNames(Project $project): void
    {
        ServerLog::query()
            ->whereIn('server_id', $project->servers()->pluck('id'))
            ->where('is_remote', false)
            ->get()
            ->each(fn (ServerLog $log): bool => $log->update(['name' => $log->server_id.'-'.$log->type.'.log']));
    }

    private function deployments(Site $site): void
    {
        $site->ensureDeploymentScriptsExist();
        $site->refresh();
        $site->deploymentScript->update([
            'content' => "cd \$SITE_PATH\ngit pull origin \$BRANCH\ncomposer install --no-dev --no-interaction --prefer-dist --optimize-autoloader\nphp artisan migrate --force\nphp artisan optimize",
        ]);

        $deployments = [
            [DeploymentStatus::FAILED, 'c7d8e9f', 'Upgrade dependencies', now()->subDays(3)],
            [DeploymentStatus::FINISHED, 'e4f5a6b', 'Fix invoice totals', now()->subDay()],
            [DeploymentStatus::FINISHED, 'a1b2c3d', 'Add billing export', now()->subHours(2)],
        ];

        foreach ($deployments as [$status, $commit, $message, $createdAt]) {
            $this->deployment($site, $status, $commit, $message, $createdAt);
        }
    }

    private function deployment(Site $site, DeploymentStatus $status, string $commit, string $message, CarbonInterface $createdAt): void
    {
        Deployment::factory()->create([
            'site_id' => $site->id,
            'deployment_script_id' => $site->deploymentScript->id,
            'log_id' => null,
            'commit_id' => $commit,
            'commit_data' => [
                'name' => 'Jane Doe',
                'email' => 'jane@example.com',
                'message' => $message,
                'url' => 'https://github.com/acme/app/commit/'.$commit,
            ],
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function metrics(Server $server): void
    {
        $server->metrics()->oldest('id')->get()->values()->each(function (Metric $metric, int $i): void {
            $memoryUsed = round(4194304 * (0.6 + 0.05 * sin($i / 5)));
            $diskUsed = round(80000 * (0.4 + 0.01 * sin($i / 9)));
            $metric->update([
                'load' => round(0.4 + 0.2 * sin($i / 6), 2),
                'cpu_usage_percent' => round(18 + 8 * sin($i / 4), 2),
                'memory_total' => 4194304,
                'memory_used' => $memoryUsed,
                'memory_free' => 4194304 - $memoryUsed,
                'disk_total' => 80000,
                'disk_used' => $diskUsed,
                'disk_free' => 80000 - $diskUsed,
                'cpu_cores' => 4,
                'cpu_physical_cores' => 2,
                'oom_kill_count' => 0,
                'uptime_seconds' => 1036800 + $i * 60,
                'reboot_required' => false,
            ]);
        });
    }

    private function ownership(User $user, Project $project): void
    {
        foreach ([ServerProvider::class, StorageProvider::class, NotificationChannel::class, SourceControl::class] as $model) {
            $model::query()->update(['user_id' => $user->id, 'project_id' => $project->id]);
        }

        User::query()->whereKeyNot($user->id)->delete();
    }

    private function serverResources(Server $server): void
    {
        CronJob::query()->where('server_id', $server->id)->update([
            'name' => 'Laravel scheduler',
            'command' => 'php /home/acme/acme.example.com/artisan schedule:run',
            'user' => 'acme',
            'frequency' => '* * * * *',
        ]);
        Worker::query()->where('server_id', $server->id)->update([
            'name' => 'queue-worker',
            'command' => 'php artisan queue:work --tries=3',
            'user' => 'acme',
        ]);
        DatabaseUser::query()->where('server_id', $server->id)->update(['status' => DatabaseUserStatus::READY]);

        ServerIpAddress::factory()->create([
            'server_id' => $server->id,
            'ip' => '203.0.113.10',
            'interface' => 'eth0',
            'type' => IpAddressType::PUBLIC,
            'is_primary' => true,
        ]);
        ServerIpAddress::factory()->create([
            'server_id' => $server->id,
            'ip' => '10.0.0.10',
            'prefix_length' => 24,
            'interface' => 'eth1',
            'type' => IpAddressType::PRIVATE,
        ]);

        BackupFile::query()->update(['database_engine' => 'mysql', 'database_version' => $server->services()->where('type', 'database')->value('version')]);
        Service::factory()->create(['server_id' => $server->id, 'type' => 'log_analysis', 'name' => 'goaccess', 'version' => 'latest', 'status' => ServiceStatus::READY]);

        Ssl::factory()->create([
            'site_id' => null,
            'server_id' => $server->id,
            'type' => SslType::CUSTOM,
            'certificate_path' => '/etc/ssl/certs/wildcard.acme.example.com.pem',
            'pk_path' => '/etc/ssl/private/wildcard.acme.example.com.pem',
            'domains' => ['*.acme.example.com'],
            'expires_at' => now()->addDays(90),
        ]);
    }

    private function autoUpdates(Project $project): void
    {
        Server::query()
            ->where('project_id', $project->id)
            ->where('name', 'db-1')
            ->update(['auto_update' => true, 'auto_update_schedule' => '0 3 * * *']);
    }

    private function aptRepositories(Server $server): void
    {
        $files = [
            '/etc/apt/sources.list.d/ubuntu.sources' => [
                'Types: deb',
                'URIs: http://archive.ubuntu.com/ubuntu/',
                'Suites: noble noble-updates noble-backports',
                'Components: main restricted universe multiverse',
                'Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg',
                '',
                'Types: deb',
                'URIs: http://security.ubuntu.com/ubuntu/',
                'Suites: noble-security',
                'Components: main restricted universe multiverse',
                'Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg',
            ],
            '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => [
                'Types: deb',
                'URIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/',
                'Suites: noble',
                'Components: main',
                'Signed-By: /etc/apt/keyrings/ondrej-php.gpg',
            ],
            '/etc/apt/sources.list.d/nodesource.list' => [
                'deb [arch=amd64 signed-by=/usr/share/keyrings/nodesource.gpg] https://deb.nodesource.com/node_22.x nodistro main',
            ],
            '/etc/apt/sources.list.d/redis.list' => [
                '# deb [signed-by=/usr/share/keyrings/redis-archive-keyring.gpg] https://packages.redis.io/deb noble main',
            ],
            '/etc/apt/sources.list.d/vito-grafana.sources' => [
                'Types: deb',
                'URIs: https://apt.grafana.com/',
                'Suites: stable',
                'Components: main',
                'Signed-By: /etc/apt/keyrings/vito-grafana.gpg',
            ],
            '/etc/apt/sources.list.d/vito-internal-tools.sources' => [
                'Types: deb',
                'URIs: https://apt.acme.example.com/',
                'Suites: noble',
                'Components: main',
                'Signed-By: /etc/apt/keyrings/vito-internal-tools.gpg',
            ],
        ];

        $output = '';
        foreach ($files as $file => $lines) {
            $output .= 'VITO_APT_FILE|'.$file.'|'.hash('sha256', $file)."\n";
            foreach ($lines as $line) {
                $output .= '|'.$line."\n";
            }
            $output .= "\n";
        }
        $output .= "VITO_APT_UPDATE\n"
            ."|Hit:1 http://archive.ubuntu.com/ubuntu noble InRelease\n"
            ."|Hit:2 http://security.ubuntu.com/ubuntu noble-security InRelease\n"
            ."|Hit:3 https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble InRelease\n"
            ."|Hit:4 https://deb.nodesource.com/node_22.x nodistro InRelease\n"
            ."|Hit:5 https://apt.grafana.com stable InRelease\n"
            ."|Err:6 https://apt.acme.example.com noble InRelease\n"
            ."|  Could not resolve 'apt.acme.example.com'\n"
            ."|W: Failed to fetch https://apt.acme.example.com/dists/noble/InRelease  Could not resolve 'apt.acme.example.com'\n\n";

        $output .= "VITO_APT_PKGS_BEGIN\n";
        foreach (['http://archive.ubuntu.com/ubuntu/' => ['noble', 'noble-updates', 'noble-backports'], 'http://security.ubuntu.com/ubuntu/' => ['noble-security']] as $uri => $suites) {
            foreach ($suites as $suite) {
                foreach (['main', 'restricted', 'universe', 'multiverse'] as $component) {
                    $output .= "VITO_APT_LIST|{$uri} {$suite} {$component}\n";
                }
            }
        }
        $output .= "VITO_APT_LIST|https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main\n"
            ."VITO_APT_LIST|https://deb.nodesource.com/node_22.x nodistro main\n"
            ."VITO_APT_LIST|https://apt.grafana.com/ stable main\n"
            ."VITO_APT_PKGS|412|http://archive.ubuntu.com/ubuntu/ noble main\n"
            ."VITO_APT_PKGS|96|http://archive.ubuntu.com/ubuntu/ noble-updates main|http://security.ubuntu.com/ubuntu/ noble-security main\n"
            ."VITO_APT_PKGS|38|https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main\n"
            ."VITO_APT_PKGS|1|https://deb.nodesource.com/node_22.x nodistro main\n"
            ."VITO_APT_PKGS|1|https://apt.grafana.com/ stable main\n"
            ."VITO_APT_PKGS_DONE\n";

        $result = AptRepositories::parse($output);

        $server->jsonUpdate('feature_data', 'apt_repositories', [
            'status' => SecurityControlStatus::READY->value,
            'started_at' => null,
            'error' => null,
            'checked_at' => now()->subMinutes(8)->toIso8601String(),
            'health_checked' => true,
            'files' => $result['files'],
            'general_errors' => $result['general_errors'],
            'repositories' => $result['repositories'],
            'package_counts' => $result['package_counts'],
        ]);
    }

    private function packageUpdates(Server $server): void
    {
        $packages = [
            ['openssl', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', 'noble-updates,noble-security', 'regular'],
            ['libssl3t64', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', 'noble-updates,noble-security', 'regular'],
            ['curl', '8.5.0-2ubuntu10.5', '8.5.0-2ubuntu10.6', 'noble-updates,noble-security', 'regular'],
            ['libcurl4t64', '8.5.0-2ubuntu10.5', '8.5.0-2ubuntu10.6', 'noble-updates,noble-security', 'regular'],
            ['nginx-common', '1.24.0-2ubuntu7.1', '1.24.0-2ubuntu7.3', 'noble-updates', 'regular'],
            ['php8.3-fpm', '8.3.6-0ubuntu0.24.04.3', '8.3.6-0ubuntu0.24.04.5', 'noble-updates,noble-security', 'regular'],
            ['tzdata', '2024a-3ubuntu1.1', '2025b-0ubuntu0.24.04', 'noble-updates', 'regular'],
            ['python3-urllib3', '2.0.7-1ubuntu0.1', '2.0.7-1ubuntu0.2', 'noble-updates,noble-security', 'regular'],
            ['openssh-client', '1:9.6p1-3ubuntu13.5', '1:9.6p1-3ubuntu13.8', 'noble-updates,noble-security', 'regular'],
            ['openssh-server', '1:9.6p1-3ubuntu13.5', '1:9.6p1-3ubuntu13.8', 'noble-updates,noble-security', 'regular'],
            ['openssh-sftp-server', '1:9.6p1-3ubuntu13.5', '1:9.6p1-3ubuntu13.8', 'noble-updates,noble-security', 'regular'],
            ['python3.12', '3.12.3-1ubuntu0.3', '3.12.3-1ubuntu0.4', 'noble-updates,noble-security', 'regular'],
            ['libpython3.12t64', '3.12.3-1ubuntu0.3', '3.12.3-1ubuntu0.4', 'noble-updates,noble-security', 'regular'],
            ['git', '1:2.43.0-1ubuntu7.1', '1:2.43.0-1ubuntu7.2', 'noble-updates,noble-security', 'regular'],
            ['libnss-systemd', '255.4-1ubuntu8.5', '255.4-1ubuntu8.6', 'noble-updates', 'held_back'],
            ['systemd', '255.4-1ubuntu8.5', '255.4-1ubuntu8.6', 'noble-updates', 'held_back'],
            ['mysql-server-8.0', '8.0.40-0ubuntu0.24.04.1', '8.0.41-0ubuntu0.24.04.1', 'noble-updates,noble-security', 'held_back'],
            ['linux-image-generic', '6.8.0-49.49', '6.8.0-51.52', 'noble-updates,noble-security', 'kernel'],
            ['linux-headers-generic', '6.8.0-49.49', '6.8.0-51.52', 'noble-updates,noble-security', 'kernel'],
        ];

        $server->jsonUpdate('feature_data', 'package_updates', [
            'packages' => array_map(fn (array $package): array => [
                'name' => $package[0],
                'current' => $package[1],
                'candidate' => $package[2],
                'security' => str_contains($package[3], '-security'),
                'kind' => $package[4],
            ], $packages),
            'approved' => ['mysql-server-8.0'],
            'ignored' => ['libnss-systemd' => '255.4-1ubuntu8.6'],
            'kernel_approved' => false,
            'notified' => collect($packages)->filter(fn (array $package): bool => $package[4] !== 'regular')->mapWithKeys(fn (array $package): array => [$package[0] => $package[2]])->all(),
        ], false);
        $server->updates = 17;
        $server->kernel_updates = 2;
        $server->last_update_check = now()->subMinutes(12);
        $server->save();
    }

    private function siteResources(Server $server, Site $site): void
    {
        $isolatedUser = IsolatedUser::factory()->create(['server_id' => $server->id, 'username' => 'acme']);
        $site->update([
            'isolated_user_id' => $isolatedUser->id,
            'user' => 'acme',
            'path' => '/home/acme/acme.example.com',
        ]);

        $ssl = $site->ssls()->firstOrFail();
        $ssl->update([
            'domains' => ['acme.example.com', 'www.acme.example.com'],
            'expires_at' => now()->addDays(75),
        ]);

        HostedDomain::factory()->create([
            'site_id' => $site->id,
            'domain' => 'acme.example.com',
            'type' => HostedDomainType::PRIMARY,
            'ssl_id' => $ssl->id,
        ]);
        HostedDomain::factory()->create([
            'site_id' => $site->id,
            'domain' => 'www.acme.example.com',
            'type' => HostedDomainType::ALIAS,
            'ssl_id' => $ssl->id,
        ]);

        foreach (['Clear cache' => 'php artisan cache:clear', 'Run migrations' => 'php artisan migrate --force', 'Build assets' => 'npm ci && npm run build'] as $name => $command) {
            Command::factory()->create(['site_id' => $site->id, 'name' => $name, 'command' => $command]);
        }

        Redirect::factory()->create(['site_id' => $site->id, 'from' => '/old-blog', 'to' => 'https://acme.example.com/blog', 'mode' => 301]);
        Redirect::factory()->create(['site_id' => $site->id, 'from' => '/docs', 'to' => 'https://docs.acme.example.com', 'mode' => 302]);
    }

    private function projectResources(User $user, Project $project, Server $server): void
    {
        $user->createToken('CI deploy', ['read', 'write', 'project:'.$project->id]);
        $user->createToken('Status dashboard', ['read']);

        $dnsProvider = DNSProvider::factory()->create([
            'user_id' => $user->id,
            'project_id' => $project->id,
            'provider' => 'cloudflare',
            'name' => 'Cloudflare',
        ]);
        $domain = Domain::factory()->create([
            'dns_provider_id' => $dnsProvider->id,
            'user_id' => $user->id,
            'project_id' => $project->id,
            'domain' => 'acme.example.com',
        ]);
        $records = [['A', 'acme.example.com', $server->ip], ['CNAME', 'www.acme.example.com', 'acme.example.com'], ['TXT', 'acme.example.com', 'v=spf1 include:_spf.example.com ~all']];
        foreach ($records as [$type, $name, $content]) {
            DNSRecord::factory()->create(['domain_id' => $domain->id, 'type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 1, 'proxied' => false]);
        }

        $script = Script::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Clear application cache', 'content' => "cd /home/acme/acme.example.com\nphp artisan optimize:clear"]);
        foreach ([[ScriptExecutionStatus::COMPLETED, 2], [ScriptExecutionStatus::FAILED, 26], [ScriptExecutionStatus::COMPLETED, 50]] as $i => [$status, $hours]) {
            $log = ServerLog::factory()->create(['server_id' => $server->id, 'name' => "{$script->id}-clear-application-cache-{$i}.log", 'type' => 'script', 'created_at' => now()->subHours($hours)]);
            ScriptExecution::factory()->create(['script_id' => $script->id, 'server_id' => $server->id, 'server_log_id' => $log->id, 'user' => 'vito', 'variables' => [], 'status' => $status, 'created_at' => now()->subHours($hours)]);
        }
        Script::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Disk usage report', 'content' => 'df -h && du -sh /home/*']);

        Workflow::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Nightly maintenance', 'payload' => $this->workflowPayload($server)]);
        Workflow::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Provision staging']);
    }

    /**
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}
     */
    private function workflowPayload(Server $server): array
    {
        $channel = NotificationChannel::query()->value('id');
        $node = fn (string $id, string $label, string $handler, int $x, int $y, array $inputs, bool $starting = false): array => [
            'id' => $id,
            'type' => 'custom',
            'position' => ['x' => $x, 'y' => $y],
            'sourcePosition' => 'right',
            'targetPosition' => 'left',
            'data' => ['label' => $label, 'action' => ['id' => $id, 'label' => $label, 'handler' => $handler, 'starting' => $starting, 'inputs' => $inputs, 'outputs' => []]],
        ];
        $edge = fn (string $source, string $target, string $status): array => [
            'id' => "{$source}-{$target}-{$status}",
            'source' => $source,
            'target' => $target,
            'data' => ['status' => $status],
            'style' => ['stroke' => $status === 'success' ? 'oklch(51.1% 0.262 276.966)' : '', 'strokeWidth' => 2],
        ];

        return [
            'nodes' => [
                $node('backup', 'Back up database', RunCommand::class, 0, 120, ['server_id' => $server->id, 'command' => 'mysqldump acme > /home/vito/backups/acme.sql', 'user' => ''], true),
                $node('cache', 'Clear cache', RunCommand::class, 320, 40, ['server_id' => $server->id, 'command' => 'cd /home/vito/acme.example.com && php artisan optimize:clear', 'user' => '']),
                $node('notify', 'Notify team', Notify::class, 640, 40, ['notification_channel_id' => $channel, 'message' => 'Nightly maintenance finished']),
                $node('alert', 'Alert on failure', Notify::class, 320, 220, ['notification_channel_id' => $channel, 'message' => 'Nightly maintenance failed']),
            ],
            'edges' => [
                $edge('backup', 'cache', 'success'),
                $edge('cache', 'notify', 'success'),
                $edge('backup', 'alert', 'failure'),
            ],
        ];
    }

    private function network(Project $project): void
    {
        $network = Network::factory()->create([
            'project_id' => $project->id,
            'name' => 'acme-private',
            'cidr' => '10.100.0.0/24',
            'cidr_canonical' => '10.100.0.0/24',
        ]);

        foreach (['app-1' => '10.100.0.1', 'db-1' => '10.100.0.2', 'worker-1' => '10.100.0.3'] as $name => $ip) {
            NetworkServer::factory()->create([
                'network_id' => $network->id,
                'server_id' => $project->servers()->where('name', $name)->value('id'),
                'ip' => $ip,
            ]);
        }

        NetworkPeer::factory()->create(['network_id' => $network->id, 'name' => 'jane-laptop', 'ip' => '10.100.0.10', 'public_key' => 'lWm0hUq8Jx3fVwYkT2p9cR6sNbA1eD5gHiKoLzQuXv0=', 'last_handshake_at' => now()->subMinutes(3)]);
        NetworkPeer::factory()->create(['network_id' => $network->id, 'name' => 'office-router', 'ip' => '10.100.0.11', 'public_key' => 'Pq4rS7tU0vW3xY6zA9bC2dE5fG8hI1jK4lM7nO0pQrs=', 'last_handshake_at' => now()->subHour()]);

        foreach (['app-1' => 3, 'db-1' => 3, 'worker-1' => 2] as $name => $hours) {
            ServerLog::factory()->create([
                'server_id' => $project->servers()->where('name', $name)->value('id'),
                'network_id' => $network->id,
                'name' => 'wireguard-sync.log',
                'type' => 'network',
                'created_at' => now()->subHours($hours),
            ]);
        }

        NetworkFirewallRule::factory()->create(['network_id' => $network->id, 'name' => 'MySQL', 'protocol' => 'tcp', 'port' => '3306']);
        NetworkFirewallRule::factory()->create(['network_id' => $network->id, 'name' => 'Redis', 'protocol' => 'tcp', 'port' => '6379']);

        $custom = Network::factory()->create([
            'project_id' => $project->id,
            'name' => 'office-lan',
            'type' => NetworkType::CUSTOM,
            'port' => null,
            'cidr' => '10.0.0.0/24',
            'cidr_canonical' => '10.0.0.0/24',
        ]);
        $server = $project->servers()->where('name', 'app-1')->firstOrFail();
        NetworkServer::factory()->create([
            'network_id' => $custom->id,
            'server_id' => $server->id,
            'ip' => '10.0.0.10',
            'server_ip_address_id' => $server->ipAddresses()->where('ip', '10.0.0.10')->value('id'),
        ]);
    }

    private function application(Project $project, Server $server): void
    {
        $application = Application::factory()->create([
            'project_id' => $project->id,
            'source_control_id' => SourceControl::query()->where('profile', 'GitHub')->value('id'),
            'name' => 'storefront',
            'repository' => 'acme/storefront',
            'runtime' => 'node',
        ]);
        $environment = Environment::factory()->create([
            'application_id' => $application->id,
            'name' => 'production',
            'slug' => 'production',
        ]);
        $component = Component::factory()->create([
            'environment_id' => $environment->id,
            'server_id' => $server->id,
            'user' => 'storefront',
            'name' => 'web',
            'status' => ComponentStatus::READY,
        ]);
        $environment->update(['primary_component_id' => $component->id]);
        ComponentCapability::factory()->for($component)->create(['capability' => 'web', 'config' => ['port' => 3000], 'status' => ComponentStatus::READY]);
        Component::factory()->create([
            'environment_id' => $environment->id,
            'server_id' => Server::query()->where('project_id', $project->id)->where('name', 'worker-1')->value('id'),
            'user' => 'storefront',
            'name' => 'queue',
            'status' => ComponentStatus::READY,
        ]);

        $deployments = [[EnvironmentDeploymentStatus::FAILED, now()->subDays(2)], [EnvironmentDeploymentStatus::FINISHED, now()->subHours(5)]];
        foreach ($deployments as [$status, $createdAt]) {
            EnvironmentDeployment::factory()->create([
                'environment_id' => $environment->id,
                'status' => $status,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $variables = ['NODE_ENV' => ['production', false], 'PORT' => ['3000', false], 'DATABASE_URL' => ['mysql://storefront:secret@10.100.0.2/storefront', true], 'STRIPE_SECRET' => ['sk_test_example', true]];
        foreach ($variables as $key => [$value, $secret]) {
            EnvironmentVariable::factory()->create(['environment_id' => $environment->id, 'key' => $key, 'value' => $value, 'is_secret' => $secret]);
        }
    }

    private function fleet(User $user, Project $project): void
    {
        $this->extraServers($user, $project, [
            ['app-2', 'aws', '203.0.113.14', '10.0.0.14'],
            ['staging-1', 'hetzner', '203.0.113.15', '10.0.0.15'],
        ]);

        $servers = $project->servers()->get()->keyBy('name');
        foreach (['app-2' => 160, 'staging-1' => 210] as $name => $days) {
            $servers[$name]->forceFill(['created_at' => now()->subDays($days)])->saveQuietly();
        }
        foreach ($servers->where('name', '!=', 'app-1') as $server) {
            $server->forceFill(['last_update_check' => now()->subHours(8)])->saveQuietly();
            Service::factory()->create(['server_id' => $server->id, 'type' => 'monitoring', 'name' => 'remote-monitor']);
        }
        Service::factory()->create(['server_id' => $servers['app-2']->id]);
        Service::factory()->create(['server_id' => $servers['staging-1']->id]);
        Service::factory()->create([
            'server_id' => $servers['db-1']->id,
            'type' => 'fail2ban',
            'name' => 'fail2ban',
            'status' => ServiceStatus::STOPPED,
            'updated_at' => now()->subMinutes(38),
        ]);

        $this->fleetMetrics($servers['app-1'], ['cpu' => 8, 'swing' => 16, 'peak' => 14, 'ripple' => 1.5, 'memory' => 58, 'disk' => 38, 'growth' => 2], 70);
        $this->fleetMetrics($servers['app-2'], ['cpu' => 12, 'swing' => 60, 'peak' => 14, 'ripple' => 3, 'memory' => 59, 'disk' => 47, 'growth' => 2]);
        $this->fleetMetrics($servers['cache-1'], ['cpu' => 7, 'swing' => 13, 'peak' => 16, 'ripple' => 1, 'memory' => 74, 'disk' => 22, 'growth' => 1]);
        $this->fleetMetrics($servers['db-1'], ['cpu' => 20, 'swing' => 36, 'peak' => 13, 'ripple' => 3, 'nightly' => 30, 'memory' => 62, 'disk' => 85, 'growth' => 3.6, 'jump' => [200, 2.6]]);
        $this->fleetMetrics($servers['staging-1'], ['cpu' => 4, 'swing' => 12, 'peak' => 11, 'ripple' => 1.5, 'memory' => 33, 'disk' => 42, 'growth' => 3, 'reboot' => 1560]);
        $this->fleetMetrics($servers['worker-1'], ['cpu' => 26, 'swing' => 34, 'peak' => 18, 'ripple' => 5, 'memory' => 48, 'disk' => 35, 'growth' => 2]);

        $this->stagingUpdates($servers['staging-1']);
        $this->fleetSites($servers->all());
    }

    /**
     * @param  array{cpu: int, swing: int, peak: int, ripple: float|int, memory: int, disk: int, growth: float|int, nightly?: int, jump?: array{int, float}, reboot?: int}  $profile
     */
    private function fleetMetrics(Server $server, array $profile, int $until = 0): void
    {
        $recent = $server->metrics()->toBase()->oldest('id')->get()->map(fn (object $row): array => Arr::except((array) $row, 'id'));

        [$jumpAt, $jump] = $profile['jump'] ?? [0, 0];
        $rows = collect(range(7 * 24 * 60, $until, 10))->map(function (int $ago) use ($server, $profile, $jumpAt, $jump): array {
            $at = now()->subMinutes($ago);
            $hour = $at->hour + $at->minute / 60;
            $traffic = (1 + cos(2 * M_PI * ($hour - $profile['peak']) / 24)) / 2 * ($at->isWeekend() ? 0.55 : 1);
            $ripple = $profile['ripple'] * (sin($ago / 47) + 0.7 * sin($ago / 19 + $server->id) + 0.5 * sin($ago / 8.3));
            $cpu = round(max(1, $profile['cpu'] + $profile['swing'] * $traffic + $ripple + ($hour >= 2 && $hour < 3 ? $profile['nightly'] ?? 0 : 0)), 2);
            $memoryUsed = round(8388608 * ($profile['memory'] + 7 * $traffic + $ripple / 3) / 100);
            $diskUsed = round(160000 * ($profile['disk'] + $profile['growth'] * (1 - $ago / 10080) + ($ago <= $jumpAt ? $jump : 0)) / 100);

            return [
                'server_id' => $server->id,
                'load' => round($cpu / 40, 2),
                'memory_total' => 8388608,
                'memory_used' => $memoryUsed,
                'memory_free' => 8388608 - $memoryUsed,
                'disk_total' => 160000,
                'disk_used' => $diskUsed,
                'disk_free' => 160000 - $diskUsed,
                'cpu_cores' => 4,
                'cpu_physical_cores' => 2,
                'cpu_usage_percent' => $cpu,
                'uptime_seconds' => 3456000 - $ago * 60,
                'oom_kill_count' => 0,
                'reboot_required' => $ago <= ($profile['reboot'] ?? -1),
                'created_at' => $at->toDateTimeString(),
                'updated_at' => $at->toDateTimeString(),
            ];
        });

        DB::transaction(function () use ($server, $rows, $recent): void {
            $server->metrics()->delete();
            $rows->chunk(500)->each(fn (Collection $chunk) => Metric::query()->insert($chunk->values()->all()));
            $recent->chunk(500)->each(fn (Collection $chunk) => Metric::query()->insert($chunk->values()->all()));
        });
    }

    private function stagingUpdates(Server $server): void
    {
        $file = '/etc/apt/sources.list.d/php.list';
        $keyring = '/usr/share/keyrings/sury-php-archive-keyring.gpg';
        $result = AptRepositories::parse('VITO_APT_FILE|'.$file.'|'.hash('sha256', $file)."\n|deb [signed-by={$keyring}] https://packages.sury.org/php/ noble main\n\n");
        $packages = [
            ['openssl', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', true],
            ['libssl3t64', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', true],
            ['curl', '8.5.0-2ubuntu10.5', '8.5.0-2ubuntu10.6', true],
            ['nginx-common', '1.24.0-2ubuntu7.1', '1.24.0-2ubuntu7.3', false],
            ['tzdata', '2024a-3ubuntu1.1', '2025b-0ubuntu0.24.04', false],
        ];

        $server->jsonUpdate('feature_data', 'apt_repositories', [
            'status' => SecurityControlStatus::READY->value,
            'checked_at' => now()->subHours(8)->toIso8601String(),
            'codename' => 'noble',
            'files' => $result['files'],
            'repositories' => $result['repositories'],
            'keys' => [$keyring => [
                'status' => 'ok',
                'fingerprints' => ['15058500A0235D97F5D10063B188E2B695BD4743'],
                'expires_at' => now()->addDays(9)->addHours(12)->toIso8601String(),
            ]],
        ], false);
        $server->jsonUpdate('feature_data', 'package_updates', [
            'packages' => array_map(fn (array $package): array => [
                'name' => $package[0],
                'current' => $package[1],
                'candidate' => $package[2],
                'security' => $package[3],
                'kind' => 'regular',
            ], $packages),
            'approved' => [],
            'ignored' => [],
        ], false);
        $server->updates = count($packages);
        $server->last_update_check = now()->subHours(8);
        $server->save();
    }

    /**
     * @param  array<string, Server>  $servers
     */
    private function fleetSites(array $servers): void
    {
        $domains = [
            'app-1' => ['blog' => 'wordpress', 'docs' => 'php', 'help' => 'laravel', 'status' => 'laravel'],
            'app-2' => ['accounts' => 'laravel', 'api' => 'laravel', 'booking' => 'laravel', 'checkout' => 'laravel', 'shop' => 'laravel', 'www' => 'wordpress'],
            'staging-1' => ['api.staging' => 'laravel', 'beta' => 'laravel', 'checkout.staging' => 'laravel', 'preview' => 'laravel', 'shop.staging' => 'laravel'],
            'worker-1' => ['events' => 'laravel', 'images' => 'laravel', 'reports' => 'laravel', 'search' => 'laravel', 'webhooks' => 'laravel'],
        ];

        $sites = [];
        $age = 20;
        foreach ($domains as $server => $types) {
            foreach ($types as $subdomain => $type) {
                $domain = $subdomain.'.example.com';
                $sites[$subdomain] = Site::factory()->create([
                    'server_id' => $servers[$server]->id,
                    'domain' => $domain,
                    'type' => $type,
                    'path' => '/home/vito/'.$domain,
                    'ssl_enabled' => true,
                    'created_at' => now()->subDays($age += 9)->subMinutes($age * 37),
                ]);
            }
        }

        $deployments = [
            'shop' => [DeploymentStatus::FINISHED, 'b2c3d4e', 'Add gift cards', now()->subHours(20)],
            'api' => [DeploymentStatus::FAILED, 'd4e5f6a', 'Add rate limits to the orders endpoint', now()->subMinutes(24)],
            'beta' => [DeploymentStatus::DEPLOYING, 'f6a7b8c', 'Redesign the onboarding flow', now()->subMinutes(2)],
        ];
        foreach ($deployments as $subdomain => $deployment) {
            $sites[$subdomain]->ensureDeploymentScriptsExist();
            $this->deployment($sites[$subdomain]->refresh(), ...$deployment);
        }

        $ssl = Ssl::factory()->create([
            'site_id' => $sites['checkout']->id,
            'type' => SslType::LETSENCRYPT,
            'domains' => ['checkout.example.com'],
            'expires_at' => now()->addDays(6)->addHours(12),
        ]);
        HostedDomain::factory()->primary()->create([
            'site_id' => $sites['checkout']->id,
            'domain' => 'checkout.example.com',
            'ssl_id' => $ssl->id,
        ]);
    }
}
