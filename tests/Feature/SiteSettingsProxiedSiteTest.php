<?php

use App\Actions\Site\UpdatePort;
use App\Actions\Webserver\GenerateCaddyConfig;
use App\Actions\Webserver\GenerateNginxConfig;
use App\Enums\DeploymentStatus;
use App\Enums\WorkerStatus;
use App\Events\SocketEvent;
use App\Exceptions\SSHError;
use App\Facades\SSH;
use App\Models\Component;
use App\Models\ComponentCapability;
use App\Models\Deployment;
use App\Models\HostedDomain;
use App\Models\Server;
use App\Models\Site;
use App\Models\Worker;
use App\SiteTypes\LaravelRust;
use App\SiteTypes\NodeSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->proxiedSite = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'isolated-foo',
        'path' => '/home/isolated-foo/app.test',
        'type' => NodeSite::id(),
        'port' => 3000,
        'type_data' => [
            'node_version' => '22',
            'package_manager' => 'npm',
            'start_command' => 'npm start',
        ],
    ]);

    $this->actingAs($this->user);
});

test('settings page exposes proxied site flags', function () {
    $this->get(route('site-settings', ['server' => $this->server, 'site' => $this->proxiedSite]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $a) => $a
            ->component('site-settings/index')
            ->where('site.is_proxied_site_type', true)
            ->where('site.start_command', 'npm start')
            ->where('site.port', 3000)
        );
});

test('update port updates site and regenerates vhost', function () {
    SSH::fake();
    Event::fake([SocketEvent::class]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'port' => 4000,
    ])->assertRedirect();

    $this->proxiedSite->refresh();
    expect($this->proxiedSite->port)->toBe(4000);

    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event) => $event->data->type === 'site.updated');
});

test('update port moves a generated start command to the new port and keeps custom ones', function (?string $custom) {
    SSH::fake();
    $this->proxiedSite->update(['type' => LaravelRust::id()]);
    $command = $custom ?? $this->proxiedSite->type()->suggestedStartCommand();
    $worker = Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->proxiedSite->id,
        'user' => 'isolated-foo',
        'name' => 'app',
        'command' => $command,
        'status' => WorkerStatus::RUNNING,
    ]);
    $this->proxiedSite->update(['type_data' => ['start_command' => $command, 'bootstrap_worker_id' => $worker->id]]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), ['port' => 4000])
        ->assertSessionHasNoErrors();

    $expected = $custom ?? 'env SERVER_HOST=127.0.0.1 SERVER_PORT=4000 ./target/release/app';
    expect($this->proxiedSite->refresh()->type_data['start_command'])->toBe($expected)
        ->and($worker->refresh()->command)->toBe($expected);
    if ($custom === null) {
        SSH::assertExecutedContains('supervisorctl restart '.$worker->id);
    }
})->with(['generated' => null, 'custom' => 'env SERVER_PORT=3000 ./target/release/app --custom']);

test('changing the port restarts only a running worker with a generated start command', function (string $type, WorkerStatus $status, bool $restarts, int $port = 4000) {
    SSH::fake();
    $this->proxiedSite->update(['type' => $type]);
    $command = $this->proxiedSite->type()->suggestedStartCommand();
    $worker = Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->proxiedSite->id,
        'user' => 'isolated-foo',
        'name' => 'app',
        'command' => $command,
        'status' => $status,
    ]);
    $this->proxiedSite->update(['type_data' => ['start_command' => $command, 'bootstrap_worker_id' => $worker->id]]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), ['port' => $port])
        ->assertSessionHasNoErrors();

    expect(collect(SSH::getExecutedCommands())->contains(fn (string $command): bool => str_contains($command, 'supervisorctl restart')))->toBe($restarts);
})->with([
    'generated' => [LaravelRust::id(), WorkerStatus::RUNNING, true],
    'failed on the old port' => [LaravelRust::id(), WorkerStatus::FAILED, true],
    'stopped by the user' => [LaravelRust::id(), WorkerStatus::STOPPED, false],
    'being stopped by the user' => [LaravelRust::id(), WorkerStatus::STOPPING, false],
    'same port' => [LaravelRust::id(), WorkerStatus::RUNNING, false, 3000],
    'same port after a failed restart' => [LaravelRust::id(), WorkerStatus::FAILED, true, 3000],
    'no port in the command' => [NodeSite::id(), WorkerStatus::RUNNING, false],
]);

test('a port change that cannot reach the worker keeps the old port, so it can be retried', function () {
    $this->proxiedSite->update(['type' => LaravelRust::id()]);
    $command = $this->proxiedSite->type()->suggestedStartCommand();
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->proxiedSite->id, 'name' => 'app', 'command' => $command]);
    $this->proxiedSite->update(['type_data' => ['start_command' => $command, 'bootstrap_worker_id' => $worker->id]]);
    SSH::fake()->execWillFail();

    expect(fn () => app(UpdatePort::class)->update($this->proxiedSite, ['port' => 4000]))->toThrow(SSHError::class)
        ->and($this->proxiedSite->refresh()->port)->toBe(3000)
        ->and($this->proxiedSite->type_data['start_command'])->toBe($command)
        ->and($worker->refresh()->command)->toBe($command);
});

test('update port keeps a worker command edited by hand', function () {
    SSH::fake();
    $this->proxiedSite->update(['type' => LaravelRust::id()]);
    $command = $this->proxiedSite->type()->suggestedStartCommand();
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->proxiedSite->id, 'name' => 'app', 'command' => $command.' --verbose']);
    $this->proxiedSite->update(['type_data' => ['start_command' => $command, 'bootstrap_worker_id' => $worker->id]]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), ['port' => 4000])
        ->assertSessionHasNoErrors();

    expect($worker->refresh()->command)->toBe($command.' --verbose');
});

test('nginx tells proxied sites the visitor address and scheme, also behind a load balancer', function () {
    HostedDomain::factory()->primary()->create(['site_id' => $this->proxiedSite->id, 'domain' => 'app.test']);

    $vhost = app(GenerateNginxConfig::class)->generate($this->proxiedSite->refresh());

    expect($vhost)->toContain(
        'set $vito_visitor_ip $remote_addr;',
        'set $vito_proxy_chain "$remote_addr $http_x_forwarded_for";',
        'if ($vito_proxy_chain ~ "^(?:10\.|',
        'set $vito_visitor_ip $1;',
        'proxy_set_header X-Real-IP $vito_visitor_ip;',
        'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;',
        'if ($http_x_forwarded_proto ~ ^https?$) {',
        'proxy_set_header X-Forwarded-Host $host;',
        'proxy_set_header X-Forwarded-Proto $vito_forwarded_proto;',
    );
});

test('caddy tells proxied sites the visitor address and scheme, also behind a load balancer', function () {
    HostedDomain::factory()->primary()->create(['site_id' => $this->proxiedSite->id, 'domain' => 'app.test']);

    expect(app(GenerateCaddyConfig::class)->generate($this->proxiedSite->refresh()))->toContain(
        'request_header X-Real-IP {remote_host}',
        'request_header @load_balancer X-Real-IP {re.visitor.1}',
        'trusted_proxies private_ranges',
        'header_up X-Forwarded-Host {host}',
    );
});

test('update port rejects component reservations without persistence or ssh', function (int|string $port) {
    SSH::fake();
    Event::fake([SocketEvent::class]);
    $component = Component::factory()->for($this->server)->create();
    ComponentCapability::factory()->for($component)->create(['capability' => 'web', 'config' => ['port' => $port]]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'port' => 4000,
    ])->assertSessionHasErrors('port');

    $this->assertDatabaseHas('sites', ['id' => $this->proxiedSite->id, 'port' => 3000]);
    expect(SSH::getExecutedCommands())->toBe([]);
    Event::assertNotDispatched(SocketEvent::class);
})->with([4000, '4000']);

test('update port ignores other servers and non web capabilities', function (bool $sameServer) {
    SSH::fake();
    Event::fake([SocketEvent::class]);
    $component = Component::factory()->for($sameServer ? $this->server : Server::factory()->create())->create();
    ComponentCapability::factory()->for($component)->create([
        'capability' => $sameServer ? 'worker' : 'web', 'config' => ['port' => 4000],
    ]);

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'port' => 4000,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('sites', ['id' => $this->proxiedSite->id, 'port' => 4000]);
    expect(SSH::getExecutedCommands())->not->toBe([]);
})->with([false, true]);

test('update port validates', function () {
    SSH::fake();

    $this->patch(route('site-settings.update-port', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'port' => 99999,
    ])->assertSessionHasErrors('port');
});

test('update start command rejects newline injection', function () {
    SSH::fake();

    $this->patch(route('site-settings.update-start-command', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'start_command' => "npm start\nuser=root",
    ])->assertSessionHasErrors('start_command');

    $this->patch(route('site-settings.update-start-command', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'start_command' => "npm start\rcommand=/bin/sh",
    ])->assertSessionHasErrors('start_command');

    $this->proxiedSite->refresh();
    expect($this->proxiedSite->type_data['start_command'])->toBe('npm start');
});

test('update start command pre first deploy stores only', function () {
    SSH::fake();

    $this->patch(route('site-settings.update-start-command', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'start_command' => 'pnpm start',
    ])->assertRedirect()
        ->assertSessionHas('info');

    $this->proxiedSite->refresh();
    expect($this->proxiedSite->type_data['start_command'])->toBe('pnpm start');
    expect($this->proxiedSite->workers()->where('name', 'app')->first())->toBeNull();
});

test('update start command with existing worker updates conf no restart', function () {
    $fake = SSH::fake();

    $worker = Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->proxiedSite->id,
        'user' => 'isolated-foo',
        'name' => 'app',
        'command' => 'npm start',
        'status' => WorkerStatus::RUNNING,
    ]);
    $this->proxiedSite->jsonUpdate('type_data', 'bootstrap_worker_id', $worker->id);

    $this->patch(route('site-settings.update-start-command', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'start_command' => 'pnpm start',
    ])->assertRedirect()
        ->assertSessionHas('warning');

    $worker->refresh();
    expect($worker->command)->toBe('pnpm start');

    $fake->assertNotExecutedContains('supervisorctl restart');
});

test('update start command with restart rewrites config and restarts', function () {
    $fake = SSH::fake();

    $worker = Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->proxiedSite->id,
        'user' => 'isolated-foo',
        'name' => 'app',
        'command' => 'npm start',
        'status' => WorkerStatus::RUNNING,
    ]);
    $this->proxiedSite->jsonUpdate('type_data', 'bootstrap_worker_id', $worker->id);

    $this->patch(route('site-settings.update-start-command', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'start_command' => 'pnpm start',
        'restart' => true,
    ])->assertRedirect()
        ->assertSessionHas('info');

    $worker->refresh();
    expect($worker->command)->toBe('pnpm start');

    $fake->assertExecutedContains("/etc/supervisor/conf.d/{$worker->id}.conf");
    $fake->assertExecutedContains("supervisorctl restart {$worker->id}:*");
});

test('worker env pre deploy returns masked site variables', function () {
    $this->proxiedSite->worker_environment = [
        ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
        ['key' => 'API_KEY', 'value' => 'secret-value', 'is_secret' => true],
    ];
    $this->proxiedSite->save();

    $this->get(route('site-settings.worker-env', ['server' => $this->server, 'site' => $this->proxiedSite]))
        ->assertOk()
        ->assertJson([
            'variables' => [
                ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
                ['key' => 'API_KEY', 'value' => '', 'is_secret' => true],
            ],
        ]);
});

test('update worker env pre deploy stores encrypted on site', function () {
    $fake = SSH::fake();

    $this->patch(route('site-settings.update-worker-env', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'variables' => [
            ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
        ],
    ])->assertRedirect()
        ->assertSessionHas('info');

    $this->proxiedSite->refresh();
    expect($this->proxiedSite->worker_environment)->toEqual([
        ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
    ]);

    $raw = (string) DB::table('sites')->where('id', $this->proxiedSite->id)->value('worker_environment');
    $this->assertStringNotContainsString('production', $raw);

    $fake->assertNotExecutedContains('supervisor');
});

test('update worker env with existing worker delegates to worker', function () {
    $fake = SSH::fake();

    $worker = Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->proxiedSite->id,
        'user' => 'isolated-foo',
        'name' => 'app',
        'command' => 'npm start',
        'status' => WorkerStatus::RUNNING,
    ]);
    $this->proxiedSite->jsonUpdate('type_data', 'bootstrap_worker_id', $worker->id);

    $this->patch(route('site-settings.update-worker-env', ['server' => $this->server, 'site' => $this->proxiedSite]), [
        'variables' => [
            ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
        ],
        'restart' => true,
    ])->assertRedirect()
        ->assertSessionHas('info');

    $worker->refresh();
    expect($worker->environment)->toEqual([
        ['key' => 'NODE_ENV', 'value' => 'production', 'is_secret' => false],
    ]);
    expect($this->proxiedSite->refresh()->worker_environment)->toBeNull();

    $fake->assertExecutedContains("/etc/supervisor/conf.d/{$worker->id}.conf");
    $fake->assertExecutedContains("supervisorctl restart {$worker->id}:*");
});

test('worker env endpoints 404 for non proxied site', function () {
    $this->get(route('site-settings.worker-env', ['server' => $this->server, 'site' => $this->site]))
        ->assertNotFound();

    $this->patch(route('site-settings.update-worker-env', ['server' => $this->server, 'site' => $this->site]), [
        'variables' => [],
    ])->assertNotFound();
});

test('needs first deploy warning present until finished deployment', function () {
    $beforeDeploy = $this->get(route('site-settings', ['server' => $this->server, 'site' => $this->proxiedSite]));
    $beforeDeploy->assertInertia(fn (AssertableInertia $a) => $a
        ->where('site.warnings', fn ($warnings) => collect($warnings)->contains(fn ($w) => $w['key'] === 'needs_first_deploy'))
    );

    Deployment::factory()->create([
        'site_id' => $this->proxiedSite->id,
        'status' => DeploymentStatus::FINISHED,
    ]);

    $afterDeploy = $this->get(route('site-settings', ['server' => $this->server, 'site' => $this->proxiedSite]));
    $afterDeploy->assertInertia(fn (AssertableInertia $a) => $a
        ->where('site.warnings', fn ($warnings) => ! collect($warnings)->contains(fn ($w) => $w['key'] === 'needs_first_deploy'))
    );
});
