<?php

use App\Actions\Service\Uninstall;
use App\Enums\ComponentStatus;
use App\Enums\OperatingSystem;
use App\Enums\ServiceStatus;
use App\Facades\SSH;
use App\Jobs\Service\InstallJob;
use App\Jobs\Service\UninstallJob;
use App\Models\Component;
use App\Models\ComponentCapability;
use App\Models\IsolatedUser;
use App\Models\Server;
use App\Models\Service;
use App\Models\Site;
use App\SSH\OS\AptSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('process manager removal protects worker capabilities before any workers exist', function () {
    SSH::fake();
    Queue::fake();
    $component = Component::factory()->create(['server_id' => $this->server->id, 'status' => ComponentStatus::READY]);
    $capability = ComponentCapability::factory()->for($component)->create(['capability' => 'worker', 'status' => ComponentStatus::READY]);
    $service = $this->server->processManager();
    $this->assertDatabaseCount('workers', 0);

    expect(fn () => app(Uninstall::class)->uninstall($service))->toThrow(ValidationException::class);
    $this->assertDatabaseHas('services', ['id' => $service->id, 'status' => ServiceStatus::READY]);
    Queue::assertNothingPushed();
    expect(SSH::getExecutedCommands())->toBeEmpty();

    $capability->delete();
    app(Uninstall::class)->uninstall($service);
    Queue::assertPushed(UninstallJob::class);
    $this->assertDatabaseHas('services', ['id' => $service->id, 'status' => ServiceStatus::UNINSTALLING]);
});

test('see services list', function () {
    $this->actingAs($this->user);

    $this->get(route('services', [
        'server' => $this->server,
    ]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('services/index'));
});

test('services index returns the inertia table', function () {
    $this->actingAs($this->user);

    $this->get(route('services', ['server' => $this->server]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('services/index')
            ->where('refreshing', false)
            ->has('services.columns')
            ->has('services.data.0.resource')
            ->has('services.data.0.networked')
        );
});

test('restart service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();
    $service->status = ServiceStatus::STOPPED;
    $service->save();

    SSH::fake('Active: active');

    $this->post(route('services.restart', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::READY);
})->with('data');

test('reload service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();
    $service->status = ServiceStatus::READY;
    $service->save();

    SSH::fake('Active: active');

    $this->post(route('services.reload', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::READY);
})->with('data');

test('failed to reload service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.reload', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('failed to restart service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.restart', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('stop service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.stop', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::STOPPED);
})->with('data');

test('failed to stop service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: active');

    $this->post(route('services.stop', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('start service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();
    $service->status = ServiceStatus::STOPPED;
    $service->save();

    SSH::fake('Active: active');

    $this->post(route('services.start', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::READY);
})->with('data');

test('failed to start service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.start', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('enable service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();
    $service->status = ServiceStatus::DISABLED;
    $service->save();

    SSH::fake('Active: active');

    $this->post(route('services.enable', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::READY);
})->with('data');

test('failed to enable service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.enable', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('disable service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: inactive');

    $this->post(route('services.disable', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::DISABLED);
})->with('data');

test('failed to disable service', function (string $name) {
    $this->actingAs($this->user);

    $service = $this->server->services()->where('name', $name)->firstOrFail();

    SSH::fake('Active: active');

    $this->post(route('services.disable', [
        'server' => $this->server,
        'service' => $service->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    $service->refresh();

    expect($service->status)->toEqual(ServiceStatus::FAILED);
})->with('data');

test('install service', function (string $name, string $type, string $version) {
    Http::fake([
        'https://api.github.com/repos/vito/vito-agent/releases/latest' => Http::response([
            'tag_name' => '0.1.0',
        ]),
    ]);
    SSH::fake('Active: active');

    $this->actingAs($this->user);

    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
    ]);

    $keys = $server->sshKey();
    if (! File::exists($keys['public_key_path']) || ! File::exists($keys['private_key_path'])) {
        $server->provider()->generateKeyPair();
    }

    $this->post(route('services.store', [
        'server' => $server,
    ]), [
        'name' => $name,
        'version' => $version,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('services', [
        'server_id' => $server->id,
        'name' => $name,
        'type' => $type,
        'status' => ServiceStatus::READY,
    ]);
})->with('installData');

test('install service creates installation log', function () {
    Http::fake([
        'https://api.github.com/repos/vito/vito-agent/releases/latest' => Http::response([
            'tag_name' => '0.1.0',
        ]),
    ]);
    SSH::fake('Active: active');

    $this->actingAs($this->user);

    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
    ]);

    $keys = $server->sshKey();
    if (! File::exists($keys['public_key_path']) || ! File::exists($keys['private_key_path'])) {
        $server->provider()->generateKeyPair();
    }

    $this->post(route('services.store', [
        'server' => $server,
    ]), [
        'name' => 'redis',
        'version' => 'latest',
    ])
        ->assertSessionDoesntHaveErrors();

    $service = $server->services()->where('name', 'redis')->firstOrFail();

    expect($service->log_id)->not->toBeNull();
    expect($service->log)->not->toBeNull();
    expect($service->log->type)->toStartWith('install-redis');

    expect($service->type_data['networking_effective'] ?? null)->toBeNull('Install never observes the live bind state, so it must not claim one.');
    expect($service->type_data['networking_checked_at'] ?? null)->toBeNull();
    $this->assertArrayNotHasKey('networking', $service->type_data);
});

test('cannot install mariadb versions unavailable on ubuntu 26', function (string|float $version) {
    SSH::fake();

    $this->actingAs($this->user);

    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'os' => OperatingSystem::UBUNTU26,
    ]);

    $this->post(route('services.store', [
        'server' => $server,
    ]), [
        'name' => 'mariadb',
        'version' => $version,
    ])
        ->assertSessionHasErrors(['version' => "MariaDB $version is not available on Ubuntu 26.04."]);

    $this->assertDatabaseMissing('services', [
        'server_id' => $server->id,
        'name' => 'mariadb',
    ]);
})->with(['10.11', '11.4', 11.4]);

test('debian service installs use debian packaging', function (string $service, string $type, string $version, string $expected, ?string $unexpected) {
    SSH::fake('Active: active');
    Event::fake();

    $this->server->update(['os' => OperatingSystem::DEBIAN13]);

    $handler = Service::factory()->create([
        'server_id' => $this->server->id,
        'type' => $type,
        'name' => $service,
        'version' => $version,
        'status' => ServiceStatus::READY,
    ]);

    $handler->handler()->install();

    SSH::assertExecutedContains($expected);
    if ($unexpected !== null) {
        SSH::assertNotExecutedContains($unexpected);
    }
})->with([
    'mysql' => ['mysql', 'database', '8.4', "'http://repo.mysql.com/apt/debian' \"\$VITO_CODENAME\" 'mysql-8.4-lts'", 'repo.mysql.com/apt/ubuntu'],
    'postgresql' => ['postgresql', 'database', '17', "sudo sed -i 's/^# *en_US.UTF-8 UTF-8/en_US.UTF-8 UTF-8/' /etc/locale.gen", null],
    'fail2ban' => ['fail2ban', 'firewall', 'latest', 'install -y fail2ban python3-systemd nftables', 'add-apt-repository'],
]);

test('ubuntu service installs keep ubuntu packaging', function (string $service, string $type, string $version, string $expected, ?string $unexpected) {
    SSH::fake('Active: active');
    Event::fake();

    $this->server->update(['os' => OperatingSystem::UBUNTU24]);

    $handler = Service::factory()->create([
        'server_id' => $this->server->id,
        'type' => $type,
        'name' => $service,
        'version' => $version,
        'status' => ServiceStatus::READY,
    ]);

    $handler->handler()->install();

    SSH::assertExecutedContains($expected);
    SSH::assertNotExecutedContains($unexpected);
})->with([
    'mysql' => ['mysql', 'database', '8.4', "'http://repo.mysql.com/apt/ubuntu' \"\$VITO_CODENAME\" 'mysql-8.4-lts'", 'repo.mysql.com/apt/debian'],
    'postgresql' => ['postgresql', 'database', '17', 'sudo locale-gen en_US.UTF-8', '/etc/locale.gen'],
    'fail2ban' => ['fail2ban', 'firewall', 'latest', 'add-apt-repository -y universe', 'python3-systemd'],
]);

test('install mariadb on ubuntu 26 skips the maxscale repository', function () {
    SSH::fake('Active: active');

    $this->actingAs($this->user);

    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'os' => OperatingSystem::UBUNTU26,
    ]);

    $keys = $server->sshKey();
    if (! File::exists($keys['public_key_path']) || ! File::exists($keys['private_key_path'])) {
        $server->provider()->generateKeyPair();
    }

    $this->post(route('services.store', [
        'server' => $server,
    ]), [
        'name' => 'mariadb',
        'version' => '11.8',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('services', [
        'server_id' => $server->id,
        'name' => 'mariadb',
        'version' => '11.8',
        'status' => ServiceStatus::READY,
    ]);

    SSH::assertExecutedContains('--skip-maxscale');
});

test('installers ensure their catalogue source', function (string $service, string $type, string $version, string $source) {
    SSH::fake('Active: active');
    Event::fake();

    $handler = Service::factory()->create([
        'server_id' => $this->server->id,
        'type' => $type,
        'name' => $service,
        'version' => $version,
        'status' => ServiceStatus::READY,
    ]);

    $handler->handler()->install();

    SSH::assertExecutedContains(AptSources::SOURCES[$source]['fingerprints'][0]);
    SSH::assertExecutedContains("'".AptSources::SOURCES[$source]['keyring']."'");
    SSH::assertExecutedContains("'".AptSources::SOURCES[$source]['file']."'");
})->with([
    'php' => ['php', 'php', '8.4', 'php-sury'],
    'mysql' => ['mysql', 'database', '8.4', 'mysql'],
    'postgresql' => ['postgresql', 'database', '17', 'postgresql'],
    'clickhouse' => ['clickhouse', 'database', '26.8', 'clickhouse'],
    'nodejs' => ['nodejs', 'nodejs', '22', 'nodejs'],
    'caddy' => ['caddy', 'webserver', 'latest', 'caddy'],
    'goaccess' => ['goaccess', 'log_analysis', 'latest', 'goaccess'],
]);

test('clickhouse install pins its version and locks down the default user', function () {
    $rendered = view('ssh.services.database.clickhouse.install', ['version' => '26.8', 'aptSource' => AptSources::view($this->server, 'clickhouse')])->render();

    expect($rendered)->toContain(
        "printf 'Package: clickhouse-*\\nPin: version %s.*\\nPin-Priority: 990\\n' '26.8' | sudo tee /etc/apt/preferences.d/vito-clickhouse",
        'apt-cache policy clickhouse-server',
        '    26.8.*) ;;',
        'VITO_SSH_ERROR: ClickHouse 26.8 packages are not available',
        '<remote_url_allow_hosts></remote_url_allow_hosts>',
        '<networks replace="replace">',
        '<ip>127.0.0.1</ip>',
        'sudo install -m 600 -o clickhouse -g clickhouse /dev/null /etc/clickhouse-server/users.d/vito.xml',
        'sudo install -m 600 -o root -g root /dev/null /etc/clickhouse-client/vito.xml',
    )
        ->and(strpos($rendered, 'install -m 600 -o root'))->toBeLessThan(strpos($rendered, '<password>${PASSWORD}</password>'))
        ->and(strpos($rendered, 'packages are not available'))->toBeLessThan(strpos($rendered, 'install -y clickhouse-server'));
});

test('clickhouse install stops before any change when a login user has its name', function () {
    $rendered = view('ssh.services.database.clickhouse.install', ['version' => '26.8', 'aptSource' => AptSources::view($this->server, 'clickhouse')])->render();

    expect($rendered)->toContain('if [ "${CLICKHOUSE_UID:-0}" -ge 1000 ]; then', 'VITO_SSH_ERROR: A Linux user named "clickhouse" already exists', 'Remove the "clickhouse" Linux account from the server')
        ->and(strpos($rendered, 'A Linux user named "clickhouse"'))->toBeLessThan(strpos($rendered, 'apt-get'));
});

test('clickhouse cannot be installed when vito manages a user with its name', function (Closure $createUser) {
    SSH::fake();
    Queue::fake();
    $this->actingAs($this->user);
    $createUser($this->server);

    $this->post(route('services.store', ['server' => $this->server]), ['name' => 'clickhouse', 'version' => '26.8'])
        ->assertSessionHasErrors(['type' => 'The Linux user "clickhouse" is used by a site, an application or the login of this server. It must be removed or renamed before ClickHouse can be installed.']);

    $this->assertDatabaseMissing('services', ['server_id' => $this->server->id, 'name' => 'clickhouse']);
    Queue::assertNothingPushed();
    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([
    'site user' => [fn (Server $server) => Site::factory()->create(['server_id' => $server->id, 'user' => 'clickhouse'])],
    'application component' => [fn (Server $server) => Component::factory()->create(['server_id' => $server->id, 'user' => 'clickhouse'])],
    'server login user' => [fn (Server $server) => $server->update(['ssh_user' => 'clickhouse'])],
]);

test('clickhouse can be installed when only an unused isolated user record has its name', function () {
    SSH::fake();
    Queue::fake();
    $this->actingAs($this->user);
    IsolatedUser::factory()->create(['server_id' => $this->server->id, 'username' => 'clickhouse']);

    $this->post(route('services.store', ['server' => $this->server]), ['name' => 'clickhouse', 'version' => '26.8'])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('services', ['server_id' => $this->server->id, 'name' => 'clickhouse', 'status' => ServiceStatus::INSTALLING]);
    Queue::assertPushed(InstallJob::class);
});

test('parse php installed version', function (string $sshOutput, string $expectedVersion) {
    /** @var Service $service */
    $service = $this->server->services()->where('name', 'php')->firstOrFail();

    expect($service->handler()->parseVersionOutput($sshOutput))->toEqual($expectedVersion);
})->with('phpVersionOutputData');

test('version falls back to the raw output when it cannot be parsed', function () {
    SSH::fake('no version here');

    /** @var Service $service */
    $service = $this->server->services()->where('name', 'php')->firstOrFail();

    expect($service->handler()->version())->toEqual('no version here');
});

test('php version command escapes the configured version', function () {
    /** @var Service $service */
    $service = $this->server->services()->where('name', 'php')->firstOrFail();
    $service->version = "8.3'; rm -rf /tmp; echo '";

    expect($service->handler()->versionCommand())->toEqual('/usr/bin/php\'8.3\'\\\'\'; rm -rf /tmp; echo \'\\\'\'\' -r \'echo PHP_VERSION;\' 2>/dev/null');
});

test('services version route is removed', function () {
    expect(Route::has('services.version'))->toBeFalse();
});

/**
 * @return array<array<string>>
 */
dataset('phpVersionOutputData', function () {
    return [
        'clean version' => ['8.4.10', '8.4.10'],
        'version with noise' => ["Deprecated: some deprecation notice in php\n8.5.2", '8.5.2'],
        'version with whitespace' => ["  8.5.1\n", '8.5.1'],
    ];
});

/**
 * @return array<array<string>>
 */
dataset('data', function () {
    return [
        ['nginx'],
        ['php'],
        ['supervisor'],
        ['redis'],
        ['mysql'],
    ];
});

/**
 * @return array<array<string>>
 */
dataset('installData', function () {
    return [
        [
            'nginx',
            'webserver',
            'latest',
        ],
        [
            'caddy',
            'webserver',
            'latest',
        ],
        [
            'php',
            'php',
            '7.4',
        ],
        [
            'nodejs',
            'nodejs',
            '16',
        ],
        [
            'supervisor',
            'process_manager',
            'latest',
        ],
        [
            'goaccess',
            'log_analysis',
            'latest',
        ],
        [
            'redis',
            'memory_database',
            'latest',
        ],
        [
            'valkey',
            'memory_database',
            'latest',
        ],
        [
            'mysql',
            'database',
            '8.4',
        ],
        [
            'mariadb',
            'database',
            '10.11',
        ],
        [
            'postgresql',
            'database',
            '16',
        ],
        [
            'clickhouse',
            'database',
            '26.3',
        ],
    ];
});
