<?php

use App\Actions\Dashboard\GetDashboardOverview;
use App\Actions\Dashboard\GetFleetResources;
use App\Actions\Server\TransferServer;
use App\Actions\Server\Update;
use App\Enums\NetworkServerStatus;
use App\Enums\OperatingSystem;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Facades\Notifier;
use App\Facades\SSH;
use App\Http\Resources\ServerResource;
use App\Jobs\Server\InstallJob;
use App\Models\Application;
use App\Models\Component;
use App\Models\Environment;
use App\Models\Network;
use App\Models\NetworkServer;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerProvider;
use App\Models\User;
use App\NotificationChannels\Email\NotificationMail;
use App\Notifications\ServerAutoUpdateCompleted;
use App\Plugins\RegisterServerProvider;
use App\ServerProviders\AWS;
use App\ServerProviders\Custom;
use App\ServerProviders\DigitalOcean;
use App\ServerProviders\Hetzner;
use App\ServerProviders\Linode;
use App\ServerProviders\Vultr;
use App\ValidationRules\RestrictedIPAddressesRule;
use Aws\CommandInterface;
use Aws\Ec2\Ec2Client;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;

uses(RefreshDatabase::class);

test('server table links are resolved without a client route catalogue', function () {
    $this->actingAs($this->user)
        ->get('/servers')
        ->assertSuccessful()
        ->assertDontSee('/ziggy/', false)
        ->assertInertia(function (AssertableInertia $page): void {
            $page->component('servers/index')->missing('ziggy');

            $table = $page->toArray()['props']['servers'];
            $column = collect($table['columns'])->firstWhere('name', 'name');
            $display = $column['displays'][0];
            $row = collect($table['data'])->firstWhere('id', $this->server->id);

            expect($display)->toHaveKey('href_key')->not->toHaveKeys(['route', 'params']);
            expect($row[$display['href_key']])->toBe(url('/servers/'.$this->server->id));
        });
});

test('create server', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store', [
        'provider' => Custom::id(),
        'name' => 'test',
        'ip' => '1.1.1.1',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [
            [
                'name' => 'ufw',
                'type' => 'firewall',
                'version' => 'latest',
            ],
        ],
    ]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'name' => 'test',
        'ip' => '1.1.1.1',
        'status' => ServerStatus::READY,
    ]);

    /** @var Server $server */
    $server = Server::where('name', 'test')->where('ip', '1.1.1.1')->first();

    $this->assertDatabaseHas('services', [
        'server_id' => $server->id,
        'type' => 'firewall',
        'name' => 'ufw',
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    SSH::assertExecutedContains("'https://mise.jdx.dev/deb' 'stable' 'main' | sudo tee '/etc/apt/sources.list.d/mise.list'");
});

test('create ubuntu 26 server uses the provider image', function (string $provider, string $endpoint, string $field, int|string $image) {
    $this->actingAs($this->user);

    Queue::fake();
    Http::fake([
        'api.hetzner.cloud/v1/ssh_keys' => Http::response(['ssh_key' => ['id' => 1]], 201),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => ['id' => 1, 'public_net' => ['ipv4' => ['ip' => '1.1.1.1']]]], 201),
        'api.linode.com/v4/linode/instances' => Http::response(['id' => 1, 'ipv4' => ['1.1.1.1']]),
        'api.digitalocean.com/v2/account/keys' => Http::response(['ssh_key' => ['id' => 1]], 201),
        'api.digitalocean.com/v2/images*' => Http::response(['images' => [
            ['id' => 24, 'name' => '24.04 (LTS) x64', 'distribution' => 'Ubuntu', 'status' => 'available', 'regions' => ['nyc1']],
            ['id' => 26, 'name' => '26.04 (LTS) x64', 'distribution' => 'Ubuntu', 'status' => 'available', 'regions' => ['nyc1']],
        ]]),
        'api.digitalocean.com/v2/droplets' => Http::response(['droplet' => ['id' => 1]], 202),
        'api.vultr.com/v2/ssh-keys' => Http::response(['ssh_key' => ['id' => 'key']], 201),
        'api.vultr.com/v2/os*' => Http::response(['os' => [
            ['id' => 2284, 'name' => 'Ubuntu 24.04 LTS x64', 'arch' => 'x64', 'family' => 'ubuntu'],
            ['id' => 2760, 'name' => 'Ubuntu 26.04 LTS x64', 'arch' => 'x64', 'family' => 'ubuntu'],
        ]]),
        'api.vultr.com/v2/instances' => Http::response(['instance' => ['id' => 'instance']], 202),
    ]);

    $serverProvider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'provider' => $provider,
        'credentials' => ['token' => 'token'],
    ]);

    $this->post(route('servers.store'), [
        'provider' => $provider,
        'server_provider' => $serverProvider->id,
        'name' => 'resolute',
        'os' => OperatingSystem::UBUNTU26->value,
        'region' => 'nyc1',
        'plan' => 'small',
    ])->assertSessionDoesntHaveErrors();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), $endpoint) && $request[$field] === $image);
    Queue::assertPushed(InstallJob::class);
})->with([
    'hetzner' => [Hetzner::id(), '/servers', 'image', 'ubuntu-26.04'],
    'linode' => [Linode::id(), '/linode/instances', 'image', 'linode/ubuntu26.04'],
    'digitalocean' => [DigitalOcean::id(), '/droplets', 'image', 26],
    'vultr' => [Vultr::id(), '/instances', 'os_id', 2760],
]);

test('create debian server uses the provider image', function (string $provider, string $endpoint, string $field, int|string $image) {
    $this->actingAs($this->user);

    Queue::fake();
    Http::fake([
        'api.hetzner.cloud/v1/ssh_keys' => Http::response(['ssh_key' => ['id' => 1]], 201),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => ['id' => 1, 'public_net' => ['ipv4' => ['ip' => '1.1.1.1']]]], 201),
        'api.linode.com/v4/linode/instances' => Http::response(['id' => 1, 'ipv4' => ['1.1.1.1']]),
        'api.digitalocean.com/v2/account/keys' => Http::response(['ssh_key' => ['id' => 1]], 201),
        'api.digitalocean.com/v2/images*' => Http::response(['images' => [
            ['id' => 99, 'name' => '13.10 x64', 'distribution' => 'Ubuntu', 'status' => 'available', 'regions' => ['nyc1']],
            ['id' => 12, 'name' => '12 x64', 'distribution' => 'Debian', 'status' => 'available', 'regions' => ['nyc1']],
            ['id' => 13, 'name' => '13 x64', 'distribution' => 'Debian', 'status' => 'available', 'regions' => ['nyc1']],
        ]]),
        'api.digitalocean.com/v2/droplets' => Http::response(['droplet' => ['id' => 1]], 202),
        'api.vultr.com/v2/ssh-keys' => Http::response(['ssh_key' => ['id' => 'key']], 201),
        'api.vultr.com/v2/os*' => Http::response(['os' => [
            ['id' => 99, 'name' => 'Ubuntu 13.10 x64', 'arch' => 'x64', 'family' => 'ubuntu'],
            ['id' => 1, 'name' => 'Debian 13 i386 (trixie)', 'arch' => 'x86', 'family' => 'debian'],
            ['id' => 2625, 'name' => 'Debian 13 x64 (trixie)', 'arch' => 'x64', 'family' => 'debian'],
        ]]),
        'api.vultr.com/v2/instances' => Http::response(['instance' => ['id' => 'instance']], 202),
    ]);

    $serverProvider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'provider' => $provider,
        'credentials' => ['token' => 'token'],
    ]);

    $this->post(route('servers.store'), [
        'provider' => $provider,
        'server_provider' => $serverProvider->id,
        'name' => 'trixie',
        'os' => OperatingSystem::DEBIAN13->value,
        'region' => 'nyc1',
        'plan' => 'small',
    ])->assertSessionDoesntHaveErrors();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), $endpoint) && $request[$field] === $image);
})->with([
    'hetzner' => [Hetzner::id(), '/servers', 'image', 'debian-13'],
    'linode' => [Linode::id(), '/linode/instances', 'image', 'linode/debian13'],
    'digitalocean' => [DigitalOcean::id(), '/droplets', 'image', 13],
    'vultr' => [Vultr::id(), '/instances', 'os_id', 2625],
]);

test('aws provisions only images compatible with the selected plan', function (OperatingSystem $os, string $plan, array $architectures, ?string $imageArchitecture) {
    SSH::fake();
    Queue::fake();
    Http::preventStrayRequests();

    $handler = new MockHandler([
        new Result(['KeyMaterial' => file_get_contents($this->server->sshKey()['private_key_path'])]),
        new Result(['GroupId' => 'sg-test']),
        new Result,
        new Result(['InstanceTypes' => [['ProcessorInfo' => ['SupportedArchitectures' => $architectures]]]]),
        new Result(['Images' => [['ImageId' => 'ami-compatible', 'CreationDate' => '2026-10-01T00:00:00Z']]]),
        new Result(['Instances' => [[
            'InstanceId' => 'i-test', 'PrivateIpAddress' => '10.0.0.10', 'Placement' => ['AvailabilityZone' => 'eu-central-1a'],
        ]]]),
    ]);
    $commands = [];
    $this->app->bind(Ec2Client::class, function ($app, array $parameters) use ($handler, &$commands): Ec2Client {
        return new Ec2Client(array_merge($parameters['args'], [
            'retries' => 0,
            'handler' => function (CommandInterface $command, RequestInterface $request) use ($handler, &$commands): PromiseInterface {
                $commands[$command->getName()] = $command->toArray();

                return $handler($command, $request);
            },
        ]));
    });
    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'provider' => AWS::id(),
        'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
    ]);

    $response = $this->actingAs($this->user)->post(route('servers.store'), [
        'provider' => AWS::id(), 'server_provider' => $provider->id,
        'name' => 'aws-architecture', 'os' => $os->value, 'region' => 'eu-central-1', 'plan' => $plan,
    ]);

    expect($commands['DescribeInstanceTypes']['InstanceTypes'])->toBe([$plan]);

    if ($imageArchitecture === null) {
        $response->assertSessionHasErrors('provider');
        expect($commands)->not->toHaveKeys(['DescribeImages', 'RunInstances']);
        Queue::assertNotPushed(InstallJob::class);

        return;
    }

    $response->assertSessionDoesntHaveErrors();
    $filters = collect($commands['DescribeImages']['Filters'])->pluck('Values', 'Name');
    $imageName = $os->isDebian()
        ? 'debian-'.$os->getVersion().'-'.$imageArchitecture.'-20261001-2618'
        : 'ubuntu/images/hvm-ssd/ubuntu-'.$os->getCodename().'-'.$os->getVersion().'-'.$imageArchitecture.'-server-20261001';

    expect($filters['architecture'])->toBe($architectures)
        ->and(fnmatch($filters['name'][0], $imageName))->toBeTrue()
        ->and($commands['DescribeImages']['Owners'])->toBe([$os->isDebian() ? '136693071363' : '099720109477'])
        ->and($commands['RunInstances']['ImageId'])->toBe('ami-compatible')
        ->and($commands['RunInstances']['InstanceType'])->toBe($plan);
    $this->assertDatabaseHas('servers', ['name' => 'aws-architecture', 'ssh_user' => $os->isDebian() ? 'admin' : 'ubuntu']);
    Queue::assertPushed(InstallJob::class);
})->with([
    'debian 12 x86' => [OperatingSystem::DEBIAN12, 't3.small', ['x86_64'], 'amd64'],
    'debian 12 arm' => [OperatingSystem::DEBIAN12, 't4g.small', ['arm64'], 'arm64'],
    'debian 13 x86' => [OperatingSystem::DEBIAN13, 't3.small', ['x86_64'], 'amd64'],
    'debian 13 arm' => [OperatingSystem::DEBIAN13, 't4g.small', ['arm64'], 'arm64'],
    'ubuntu x86' => [OperatingSystem::UBUNTU24, 't3.small', ['x86_64'], 'amd64'],
    'ubuntu arm' => [OperatingSystem::UBUNTU24, 't4g.small', ['arm64'], 'arm64'],
    'unsupported architecture' => [OperatingSystem::DEBIAN13, 'unsupported', ['i386'], null],
    'missing architecture' => [OperatingSystem::DEBIAN13, 'unknown', [], null],
]);

test('create debian server prepares the base system', function (OperatingSystem $os) {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store', [
        'provider' => Custom::id(),
        'name' => 'debian',
        'ip' => '1.1.1.1',
        'port' => '22',
        'os' => $os->value,
        'services' => [],
    ]))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo() { env "$@"; }');
    SSH::assertExecutedContains('install -y sudo psmisc openssl');
    SSH::assertExecutedContains('PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"');
    SSH::assertExecutedContains('install -y --no-install-recommends cron');
    SSH::assertExecutedContains('install -y wget lsb-release rsyslog logrotate curl');
    SSH::assertNotExecutedContains('software-properties-common');
})->with([OperatingSystem::DEBIAN12, OperatingSystem::DEBIAN13]);

test('create ubuntu server keeps its base system steps', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store', [
        'provider' => Custom::id(),
        'name' => 'ubuntu',
        'ip' => '1.1.1.1',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU24->value,
        'services' => [],
    ]))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('install -y software-properties-common curl');
    SSH::assertNotExecutedContains('install -y sudo psmisc openssl');
    SSH::assertNotExecutedContains('--no-install-recommends cron');
    SSH::assertNotExecutedContains('/etc/environment');
});

test('create custom server rejects restricted ip addresses', function (string $ip, bool $restricted) {
    $this->actingAs($this->user);
    Storage::fake();
    SSH::fake('user_not_found');

    $response = $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'restricted',
        'ip' => $ip,
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
    ]);

    $restricted ? $response->assertSessionHasErrors('ip') : $response->assertSessionDoesntHaveErrors('ip');
})->with([
    'loopback' => ['127.0.0.1', true],
    'other loopback' => ['127.0.0.2', true],
    'unspecified' => ['0.0.0.0', true],
    'link local metadata' => ['169.254.169.254', true],
    'ipv6 loopback' => ['::1', true],
    'expanded ipv6 loopback' => ['0:0:0:0:0:0:0:1', true],
    'ipv4 mapped loopback' => ['::ffff:127.0.0.1', true],
    'ipv6 link local' => ['fe80::1', true],
    'nat64 loopback' => ['64:ff9b::7f00:1', true],
    '6to4 loopback' => ['2002:7f00:1::', true],
    'public ipv6' => ['2606:4700::1111', false],
    'private lan' => ['192.168.1.10', false],
    'public' => ['1.1.1.1', false],
]);

test('restricted ip addresses accept custom ranges from config', function () {
    config()->set('core.restricted_ip_addresses', ['10.20.0.0/16', '192.168.1.77']);

    expect(RestrictedIPAddressesRule::isRestricted('10.20.5.5'))->toBeTrue()
        ->and(RestrictedIPAddressesRule::isRestricted('192.168.1.77'))->toBeTrue()
        ->and(RestrictedIPAddressesRule::isRestricted('10.21.0.1'))->toBeFalse();
});

test('create server rejects a wildcard provider', function () {
    $this->actingAs($this->user);

    $this->post(route('servers.store'), [
        'provider' => '*',
        'name' => 'wildcard',
        'os' => OperatingSystem::DEBIAN13->value,
    ])->assertSessionHasErrors('provider');
});

test('provider that does not declare debian cannot create a debian server', function () {
    $this->actingAs($this->user);

    RegisterServerProvider::make('plugin-provider')
        ->label('Plugin')
        ->handler(Custom::class)
        ->defaultUser('root')
        ->register();

    expect(config('server-provider.providers.plugin-provider.operating_systems'))
        ->toBe(['ubuntu_22', 'ubuntu_24', 'ubuntu_26']);

    $this->post(route('servers.store'), [
        'provider' => 'plugin-provider',
        'name' => 'plugin',
        'os' => OperatingSystem::DEBIAN13->value,
    ])->assertSessionHasErrors('os');
});

test('provider cannot declare a value that is not an operating system', function () {
    $this->actingAs($this->user);

    RegisterServerProvider::make('plugin-provider')
        ->label('Plugin')
        ->handler(Custom::class)
        ->operatingSystems(['freebsd_14'])
        ->register();

    $this->post(route('servers.store'), [
        'provider' => 'plugin-provider',
        'name' => 'plugin',
        'os' => 'freebsd_14',
    ])->assertSessionHasErrors('os');
});

test('cannot create debian server with an unavailable service version', function (OperatingSystem $os, string $service, string $type, string $version, string $error) {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'debian',
        'ip' => '8.8.8.8',
        'port' => '22',
        'os' => $os->value,
        'services' => [
            [
                'name' => $service,
                'type' => $type,
                'version' => $version,
            ],
        ],
    ])->assertSessionHasErrors(['services.0.version' => $error]);
})->with([
    [OperatingSystem::DEBIAN13, 'mariadb', 'database', '11.4', 'MariaDB 11.4 is not available on Debian 13.'],
    [OperatingSystem::DEBIAN13, 'mariadb', 'database', '10.11', 'MariaDB 10.11 is not available on Debian 13.'],
    [OperatingSystem::DEBIAN12, 'valkey', 'memory_database', 'latest', 'Valkey latest is not available on Debian 12.'],
]);

test('create server with several database services keeps one default', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');
    Queue::fake();

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'multi-db',
        'ip' => '8.8.8.8',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU24->value,
        'services' => [
            ['name' => 'mysql', 'type' => 'database', 'version' => '8.4'],
            ['name' => 'postgresql', 'type' => 'database', 'version' => '17'],
        ],
    ])->assertSessionDoesntHaveErrors();

    /** @var Server $server */
    $server = Server::query()->where('name', 'multi-db')->firstOrFail();

    expect($server->databaseServices()->count())->toBe(2)
        ->and($server->databaseServices()->where('is_default', 1)->pluck('name')->all())->toBe(['mysql']);
});

test('cannot create server with mysql and mariadb', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'clash',
        'ip' => '8.8.8.8',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU24->value,
        'services' => [
            ['name' => 'mysql', 'type' => 'database', 'version' => '8.4'],
            ['name' => 'mariadb', 'type' => 'database', 'version' => '11.8'],
        ],
    ])->assertSessionHasErrors(['services' => 'MySQL and MariaDB cannot be installed side by side: their apt packages conflict.']);

    $this->assertDatabaseMissing('servers', ['name' => 'clash']);
});

test('cannot create ubuntu 26 server with an unavailable service version', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'resolute',
        'ip' => '8.8.8.8',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU26->value,
        'services' => [
            [
                'name' => 'mariadb',
                'type' => 'database',
                'version' => '11.4',
            ],
        ],
    ])->assertSessionHasErrors(['services.0.version' => 'MariaDB 11.4 is not available on Ubuntu 26.04.']);

    $this->assertDatabaseMissing('servers', [
        'name' => 'resolute',
    ]);
});

test('delete server', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);
});

test('cannot delete on provider', function () {
    Mail::fake();
    Http::fake([
        '*' => Http::response([], 401),
    ]);

    $this->actingAs($this->user);

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 1,
            'ssh_key_id' => 1,
        ],
    ]);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
        'delete_from_provider' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);

    Mail::assertSent(NotificationMail::class);
});

test('delete server destroys provider vm when opted in', function () {
    Http::fake();

    $this->actingAs($this->user);

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 42,
            'ssh_key_id' => 1,
        ],
    ]);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
        'delete_from_provider' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), '/servers/42'));
});

test('delete server keeps provider vm when opted out', function () {
    Http::fake();

    $this->actingAs($this->user);

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 42,
            'ssh_key_id' => 1,
        ],
    ]);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
        'delete_from_provider' => false,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);

    Http::assertNothingSent();
});

test('delete server requires delete from provider for non custom', function () {
    $this->actingAs($this->user);

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 42,
            'ssh_key_id' => 1,
        ],
    ]);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
    ])
        ->assertSessionHasErrors('delete_from_provider');

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
    ]);
});

test('api delete server defaults to destroying provider vm', function () {
    Http::fake();

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 99,
            'ssh_key_id' => 1,
        ],
    ]);

    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->deleteJson(route('api.projects.servers.delete', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]))
        ->assertNoContent();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), '/servers/99'));
});

test('api delete server can opt out of provider destruction', function () {
    Http::fake();

    $provider = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Hetzner::id(),
        'credentials' => [
            'token' => 'token',
        ],
    ]);

    $this->server->update([
        'provider' => Hetzner::id(),
        'provider_id' => $provider->id,
        'provider_data' => [
            'hetzner_id' => 99,
            'ssh_key_id' => 1,
        ],
    ]);

    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->deleteJson(route('api.projects.servers.delete', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]), ['delete_from_provider' => false])
        ->assertNoContent();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);

    Http::assertNothingSent();
});

test('check connection is ready', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->server->update(['status' => ServerStatus::DISCONNECTED]);

    $this->patch(route('servers.status', $this->server))
        ->assertSessionHas('success', 'Server status is '.ServerStatus::READY->getText());

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'status' => ServerStatus::READY,
    ]);
});

test('connection failed', function () {
    SSH::fake()->connectionWillFail();

    $this->actingAs($this->user);

    $this->server->update(['status' => ServerStatus::READY]);

    $this->patch(route('servers.status', $this->server))
        ->assertSessionHas('gray', 'Server status is '.ServerStatus::DISCONNECTED->getText());

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'status' => ServerStatus::DISCONNECTED,
    ]);
});

test('reboot server', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('servers.reboot', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'status' => ServerStatus::DISCONNECTED,
    ]);
});

test('edit server', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => 'new-name',
        'ip' => $this->server->ip,
        'port' => $this->server->port,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'name' => 'new-name',
    ]);
});

test('edit server ip address', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => $this->server->name,
        'ip' => '2.2.2.2',
        'port' => $this->server->port,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'ip' => '2.2.2.2',
        'status' => ServerStatus::READY,
    ]);
});

test('edit server ip address and disconnect', function () {
    SSH::fake()->connectionWillFail();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => $this->server->name,
        'ip' => '2.2.2.2',
        'port' => 2222,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'ip' => '2.2.2.2',
        'port' => 2222,
        'status' => ServerStatus::DISCONNECTED,
    ]);
});

test('check updates', function () {
    SSH::fake('Available updates:10');

    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->server->refresh();
    expect($this->server->updates)->toEqual(10);
});

test('check updates splits kernel updates', function () {
    SSH::fake("Available updates:5\nKernel updates:2");

    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->server->refresh();
    expect($this->server->updates)->toEqual(5);
    expect($this->server->kernel_updates)->toEqual(2);
});

test('kernel update warning is exposed', function () {
    $this->server->update(['kernel_updates' => 1]);

    $warnings = collect($this->server->getWarnings());

    expect($warnings->contains(fn (array $w): bool => $w['key'] === 'kernel_update_available' && $w['count'] === 1))->toBeTrue();
});

test('update server', function () {
    SSH::fake('Available updates:0');

    $this->actingAs($this->user);

    $this->post(route('servers.update', $this->server), ['kernel_approved' => false])
        ->assertSessionDoesntHaveErrors();

    $this->server->refresh();

    expect($this->server->status)->toEqual(ServerStatus::READY);
    expect($this->server->updates)->toEqual(0);
});

test('os upgrade parses markers', function () {
    SSH::fake("Packages upgraded:7\nReboot required:1");

    $result = $this->server->os()->upgrade();

    expect($result['upgraded'])->toBe(7);
    expect($result['reboot_required'])->toBeTrue();
});

test('auto update notifies when packages upgraded', function () {
    SSH::fake("Packages upgraded:3\nReboot required:1\nAvailable updates:0\nKernel updates:2");
    Notifier::spy();

    app(Update::class)->update($this->server, notify: true);

    Notifier::shouldHaveReceived('send')->withArgs(
        function (object $notifiable, object $notification): bool {
            if (! $notification instanceof ServerAutoUpdateCompleted) {
                return false;
            }

            $text = $notification->rawText();

            return str_contains($text, 'Packages upgraded: 3')
                && str_contains($text, 'Kernel updates available: 2')
                && str_contains($text, 'rebooted');
        }
    )->once();
});

test('manual update does not notify', function () {
    SSH::fake("Packages upgraded:3\nReboot required:1\nAvailable updates:0\nKernel updates:2");
    Notifier::spy();

    app(Update::class)->update($this->server);

    Notifier::shouldNotHaveReceived('send');
});

test('auto update is silent when nothing changed', function () {
    SSH::fake("Packages upgraded:0\nReboot required:0\nAvailable updates:0\nKernel updates:0");
    Notifier::spy();

    app(Update::class)->update($this->server, notify: true);

    Notifier::shouldNotHaveReceived('send');
});

test('only owner can transfer server', function () {
    $this->actingAs($this->user);

    $oldProject = $this->server->project;
    $oldProject->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create([
        'name' => 'New Project',
    ]);
    $newProject->users()->create([
        'user_id' => $this->user->id,
        'role' => UserRole::OWNER,
    ]);

    $this->post(route('servers.transfer', $this->server), [
        'project_id' => $newProject->id,
    ])
        ->assertForbidden();
});

test('transfer server', function (UserRole $role): void {
    $this->actingAs($this->user);

    $oldProject = $this->server->project;
    $oldProject->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create([
        'name' => 'New Project',
    ]);
    $newProject->users()->create([
        'user_id' => $this->user->id,
        'role' => $role,
    ]);

    $this->post(route('servers.transfer', $this->server), [
        'project_id' => $newProject->id,
    ])
        ->assertRedirect(route('server-settings', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'project_id' => $newProject->id,
    ]);

    expect($this->user->refresh()->current_project_id)->toEqual($newProject->id);
})->with([UserRole::OWNER, UserRole::ADMIN]);

test('a server cannot be transferred while an update run is in progress', function () {
    $this->actingAs($this->user);
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => UserRole::OWNER]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create(['name' => 'New Project']);
    $newProject->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    $this->server->update(['status' => ServerStatus::UPDATING]);
    $projectId = $this->server->project_id;

    $this->post(route('servers.transfer', $this->server), ['project_id' => $newProject->id])
        ->assertSessionHasErrors(['project_id' => 'Wait for the update run to finish before transferring this server.']);

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $projectId]);
});

test('a server cannot be transferred while an update job holds the run lock, whatever its status', function () {
    $this->actingAs($this->user);
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => UserRole::OWNER]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create(['name' => 'New Project']);
    $newProject->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    $this->server->update(['status' => ServerStatus::READY]);
    $projectId = $this->server->project_id;
    $runLock = $this->server->updateRunLock();
    $runLock->get();

    try {
        $this->post(route('servers.transfer', $this->server), ['project_id' => $newProject->id])
            ->assertSessionHasErrors(['project_id' => 'Wait for the update run to finish before transferring this server.']);
    } finally {
        $runLock->release();
    }

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $projectId]);

    $this->post(route('servers.transfer', $this->server), ['project_id' => $newProject->id])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $newProject->id]);
});

test('transferring a server clears its pending update approvals', function () {
    $this->actingAs($this->user);
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => UserRole::OWNER]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create(['name' => 'New Project']);
    $newProject->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    $this->server->jsonUpdate('feature_data', 'package_updates', [
        'packages' => [['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back']],
        'approved' => ['libfoo'],
        'kernel_approved' => true,
        'ignored' => ['libbar' => '2.0'],
        'notified' => ['libfoo' => '1.1'],
    ]);

    $this->post(route('servers.transfer', $this->server), ['project_id' => $newProject->id])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $newProject->id]);
    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe([])
        ->and($stored['kernel_approved'])->toBeFalse()
        ->and($stored['ignored'])->toBe([])
        ->and($stored['notified'])->toBe([])
        ->and($stored['packages'])->toHaveCount(1);
});

test('transferring a server clears the dashboard caches', function (): void {
    $oldProject = $this->server->project;
    $oldProject->users()->where('user_id', $this->user->id)->update(['role' => UserRole::OWNER]);

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create(['name' => 'New Project']);
    $newProject->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    $overview = app(GetDashboardOverview::class);
    $fleet = app(GetFleetResources::class);
    foreach ([$oldProject, $newProject] as $project) {
        $overview->get($project);
        $fleet->get($project, '24h');
        $fleet->get($project, '7d');
    }

    app(TransferServer::class)->transfer($this->user, $this->server, ['project_id' => $newProject->id]);

    foreach ([$oldProject, $newProject] as $project) {
        foreach (['overview', 'resources:24h', 'resources:7d'] as $key) {
            expect(Cache::has("dashboard:{$project->id}:{$key}"))->toBeFalse();
        }
    }

    expect($overview->get($oldProject)['servers'])->toBe([])
        ->and(array_column($overview->get($newProject)['servers'], 'id'))->toBe([$this->server->id]);
});

test('transferring a server clears the cache of the project it was really in', function (): void {
    $oldProject = $this->server->project;

    /** @var Project $newProject */
    $newProject = $this->user->projects()->create(['name' => 'New Project']);
    $newProject->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    app(GetDashboardOverview::class)->get($oldProject);
    $this->server->project_id = $newProject->id;

    app(TransferServer::class)->transfer($this->user, $this->server, ['project_id' => $newProject->id]);

    expect(Cache::has("dashboard:{$oldProject->id}:overview"))->toBeFalse();
});

test('server transfer refreshes placement under a transaction before saving', function () {
    $project = Project::factory()->create();
    $project->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);
    Server::query()->whereKey($this->server->id)->update(['name' => 'Fresh server']);
    $depth = DB::transactionLevel();
    $retrieved = false;
    Event::listen('eloquent.retrieved: '.Server::class, function () use ($depth, &$retrieved): void {
        $retrieved = true;
        expect(DB::transactionLevel())->toBeGreaterThan($depth);
    });
    Event::listen('eloquent.updating: '.Server::class, function () use ($depth): void {
        expect(DB::transactionLevel())->toBeGreaterThan($depth);
    });

    $server = app(TransferServer::class)->transfer($this->user, $this->server, ['project_id' => $project->id]);

    expect($retrieved)->toBeTrue()->and($server->name)->toBe('Fresh server');
    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $project->id]);
});

test('cannot transfer a server to a read-only project', function (): void {
    $project = Project::factory()->create();
    $project->users()->create([
        'user_id' => $this->user->id,
        'role' => UserRole::USER,
    ]);

    $this->actingAs($this->user)
        ->post(route('servers.transfer', $this->server), [
            'project_id' => $project->id,
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'project_id' => $this->server->project_id,
    ]);
    expect($this->user->refresh()->current_project_id)->toBe($this->server->project_id);
});

test('cannot transfer a server hosting components and names their environments', function (): void {
    $application = Application::factory()->create(['project_id' => $this->server->project_id, 'name' => 'Store']);
    $environment = Environment::factory()->for($application)->create(['name' => 'Production']);
    $otherEnvironment = Environment::factory()->for($application)->create(['name' => 'Staging']);
    Component::factory()->for($environment)->for($this->server)->create();
    Component::factory()->for($environment)->for($this->server)->create(['user' => 'other']);
    Component::factory()->for($otherEnvironment, 'environment')->for($this->server)->create();
    $project = Project::factory()->create();
    $project->users()->create(['user_id' => $this->user->id, 'role' => UserRole::OWNER]);

    $this->actingAs($this->user)->postJson(route('servers.transfer', $this->server), ['project_id' => $project->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'project_id' => 'This server hosts components in the following environments: Store / Production, Store / Staging. Remove them before transferring it.',
        ]);

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $application->project_id]);
    expect($this->user->refresh()->current_project_id)->toBe($application->project_id);
});

test('cannot transfer a server while network memberships remain', function (NetworkServerStatus $status): void {
    SSH::fake();
    Queue::fake();

    $network = Network::factory()->create(['project_id' => $this->server->project_id]);
    $member = NetworkServer::factory()->create([
        'network_id' => $network->id,
        'server_id' => $this->server->id,
        'status' => $status,
    ]);
    $project = Project::factory()->create();
    $project->users()->create([
        'user_id' => $this->user->id,
        'role' => UserRole::OWNER,
    ]);

    $this->actingAs($this->user)
        ->postJson(route('servers.transfer', $this->server), [
            'project_id' => $project->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_id');

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'project_id' => $network->project_id,
    ]);
    $this->assertDatabaseHas('network_servers', [
        'id' => $member->id,
        'network_id' => $network->id,
        'server_id' => $this->server->id,
        'status' => $status->value,
    ]);
    Queue::assertNothingPushed();
})->with(NetworkServerStatus::cases());

test('user role can view server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::USER,
    ]);

    $this->actingAs($this->user);

    $this->get(route('servers.show', $this->server))
        ->assertOk();
});

test('admin role can view server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    $this->actingAs($this->user);

    $this->get(route('servers.show', $this->server))
        ->assertOk();
});

test('owner role can view server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    $this->actingAs($this->user);

    $this->get(route('servers.show', $this->server))
        ->assertOk();
});

test('user role cannot create server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::USER,
    ]);

    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'test-user-server',
        'ip' => '2.2.2.2',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [
            [
                'name' => 'ufw',
                'type' => 'firewall',
                'version' => 'latest',
            ],
        ],
    ])
        ->assertForbidden();
});

test('admin role can create server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'test-admin-server',
        'ip' => '3.3.3.3',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [
            [
                'name' => 'ufw',
                'type' => 'firewall',
                'version' => 'latest',
            ],
        ],
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'name' => 'test-admin-server',
        'ip' => '3.3.3.3',
    ]);
});

test('owner role can create server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'test-owner-server',
        'ip' => '4.4.4.4',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [
            [
                'name' => 'ufw',
                'type' => 'firewall',
                'version' => 'latest',
            ],
        ],
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'name' => 'test-owner-server',
        'ip' => '4.4.4.4',
    ]);
});

test('user role cannot update server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::USER,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => 'new-name',
        'ip' => $this->server->ip,
        'port' => $this->server->port,
    ])
        ->assertForbidden();
});

test('admin role can update server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => 'new-name',
        'ip' => $this->server->ip,
        'port' => $this->server->port,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'name' => 'new-name',
    ]);
});

test('owner role can update server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('server-settings.update', $this->server), [
        'name' => 'new-name',
        'ip' => $this->server->ip,
        'port' => $this->server->port,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'name' => 'new-name',
    ]);
});

test('user role cannot delete server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::USER,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
    ])
        ->assertForbidden();
});

test('admin role cannot delete server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
    ])
        ->assertForbidden();
});

test('owner role can delete server', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->delete(route('servers.destroy', $this->server), [
        'name' => $this->server->name,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', [
        'id' => $this->server->id,
    ]);
});

test('user role cannot manage server operations', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::USER,
    ]);

    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('servers.reboot', $this->server))
        ->assertForbidden();

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertForbidden();

    $this->post(route('servers.update', $this->server), ['kernel_approved' => false])
        ->assertForbidden();
});

test('admin role can manage server operations', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::ADMIN,
    ]);

    SSH::fake('Available updates:10');

    $this->actingAs($this->user);

    $this->post(route('servers.reboot', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->server->update(['status' => ServerStatus::READY]);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertSessionDoesntHaveErrors();

    SSH::fake('Available updates:0');
    $this->post(route('servers.update', $this->server), ['kernel_approved' => false])
        ->assertSessionDoesntHaveErrors();
});

test('owner role can manage server operations', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update([
        'role' => UserRole::OWNER,
    ]);

    SSH::fake('Available updates:10');

    $this->actingAs($this->user);

    $this->post(route('servers.reboot', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->server->update(['status' => ServerStatus::READY]);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertSessionDoesntHaveErrors();

    SSH::fake('Available updates:0');
    $this->post(route('servers.update', $this->server), ['kernel_approved' => false])
        ->assertSessionDoesntHaveErrors();
});

test('cannot create server with unauthorized provider', function () {
    $this->actingAs($this->user);

    $otherUser = User::factory()->create();
    $unauthorizedProvider = ServerProvider::factory()->create([
        'user_id' => $otherUser->id,
        'provider' => Hetzner::id(),
        'credentials' => ['token' => 'test-token'],
    ]);

    Storage::fake();
    SSH::fake('user_not_found');

    $this->post(route('servers.store'), [
        'provider' => Hetzner::id(),
        'server_provider' => $unauthorizedProvider->id,
        'name' => 'test-unauthorized-server',
        'os' => OperatingSystem::UBUNTU22->value,
        'plan' => 'cx11',
        'region' => 'nbg1',
        'services' => [
            [
                'name' => 'ufw',
                'type' => 'firewall',
                'version' => 'latest',
            ],
        ],
    ])
        ->assertSessionHasErrors(['server_provider' => 'The selected server provider is invalid.']);

    $this->assertDatabaseMissing('servers', [
        'name' => 'test-unauthorized-server',
    ]);
});

test('cannot create server with ssh connection failure', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake()->connectionWillFail();

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'test-connection-fail',
        'ip' => '5.5.5.5',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [],
    ])
        ->assertSessionHasErrors();

    $this->assertDatabaseMissing('servers', [
        'name' => 'test-connection-fail',
    ]);
});

test('cannot create server on vito server', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('vito_managed_host');

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'test-vito-server',
        'ip' => '6.6.6.6',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [],
    ])
        ->assertSessionHasErrors();

    $this->assertDatabaseMissing('servers', [
        'name' => 'test-vito-server',
    ]);
});

test('can create server on a host that vito did not set up', function () {
    $this->actingAs($this->user);

    Storage::fake();
    SSH::fake('ok');

    $this->post(route('servers.store'), [
        'provider' => Custom::id(),
        'name' => 'fresh-host',
        'ip' => '7.7.7.7',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [],
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'name' => 'fresh-host',
        'ip' => '7.7.7.7',
    ]);
});

test('server resource falls back to the configured ssh user', function () {
    config(['core.ssh_user' => 'deploy']);
    $this->server->forceFill(['ssh_user' => null])->save();

    $data = (new ServerResource($this->server))->toArray(request());

    expect($data['ssh_user'])->toBe('deploy');
});

test('creating a server answers the same for missing and inaccessible server providers', function () {
    $provider = ServerProvider::factory()->create(['user_id' => User::factory()->create()->id, 'provider' => Hetzner::id()]);
    $this->actingAs($this->user);

    $answers = array_map(fn (int $id): string => $this->postJson(route('servers.store'), [
        'provider' => Hetzner::id(),
        'name' => 'test',
        'os' => OperatingSystem::UBUNTU24->value,
        'server_provider' => $id,
    ])->assertUnprocessable()->assertJsonValidationErrors('server_provider')->getContent(), [999999, $provider->id]);

    expect($answers[1])->toBe($answers[0]);
});
