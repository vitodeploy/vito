<?php

use App\Actions\Database\SyncDatabases;
use App\Actions\Database\SyncDatabaseUsers;
use App\Actions\Network\CreateNetwork;
use App\Actions\Service\Uninstall;
use App\Enums\BackupType;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Facades\SSH;
use App\Jobs\Service\UpdateVitoAgentConfigJob;
use App\Models\Backup;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Service;
use App\Models\StorageProvider;
use App\Models\Worker;
use App\Services\Webserver\Caddy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

test('uninstall vito agent', function () {
    SSH::fake();

    $this->server->monitoring()?->delete();

    $service = Service::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'vito-agent',
        'type' => 'monitoring',
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    app(Uninstall::class)->uninstall($this->server->monitoring());

    $this->assertDatabaseMissing('services', [
        'id' => $service->id,
    ]);
});

test('uninstalling service dispatches agent config update', function () {
    SSH::fake();
    Bus::fake([UpdateVitoAgentConfigJob::class]);

    Service::factory()->vitoAgent()->create(['server_id' => $this->server->id]);

    $redis = $this->server->services()->where('name', 'redis')->firstOrFail();

    app(Uninstall::class)->uninstall($redis);

    $this->assertDatabaseMissing('services', ['id' => $redis->id]);
    Bus::assertDispatched(UpdateVitoAgentConfigJob::class);
});

test('uninstalling vito agent does not dispatch agent config update', function () {
    SSH::fake();
    Bus::fake([UpdateVitoAgentConfigJob::class]);

    $this->server->monitoring()?->delete();

    Service::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'vito-agent',
        'type' => 'monitoring',
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    app(Uninstall::class)->uninstall($this->server->monitoring());

    Bus::assertNotDispatched(UpdateVitoAgentConfigJob::class);
});

test('cannot uninstall nginx', function () {
    SSH::fake();

    $this->expectException(ValidationException::class);

    app(Uninstall::class)->uninstall($this->server->webserver());
});

test('cannot uninstall caddy', function () {
    SSH::fake();

    $caddy = $this->server->webserver();
    $caddy->update(['name' => Caddy::id()]);

    $this->expectException(ValidationException::class);

    app(Uninstall::class)->uninstall($caddy);
});

test('cannot uninstall mysql', function () {
    SSH::fake();

    Database::factory()->create([
        'server_id' => $this->server->id,
    ]);

    DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
    ]);

    try {
        app(Uninstall::class)->uninstall($this->server->database());
        $this->fail('The uninstall was not refused.');
    } catch (ValidationException $e) {
        expect($e->errors()['service'])->toBe(['You have database(s) on this service.', 'You have database user(s) on this service.']);
    }
});

function vitoPestUnitUninstallTestAddPostgresql(array $typeData = []): Service
{
    return test()->server->services()->create([
        'type' => 'database',
        'name' => 'postgresql',
        'version' => '17',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
        'type_data' => $typeData,
    ]);
}

test('uninstall postgresql while mysql owns databases', function () {
    SSH::fake();

    Database::factory()->create(['server_id' => $this->server->id]);
    DatabaseUser::factory()->create(['server_id' => $this->server->id]);
    $postgresql = vitoPestUnitUninstallTestAddPostgresql();

    app(Uninstall::class)->uninstall($postgresql);

    $this->assertDatabaseMissing('services', ['id' => $postgresql->id]);
});

test('uninstall clickhouse unless it owns a real database', function (string $databases, bool $allowed) {
    SSH::fake($databases);

    Database::factory()->create(['server_id' => $this->server->id]);
    DatabaseUser::factory()->create(['server_id' => $this->server->id]);
    $clickhouse = $this->server->services()->create([
        'type' => 'database',
        'name' => 'clickhouse',
        'version' => '26.8',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
        'type_data' => ['needs_sync' => ['databases', 'users']],
    ]);
    app(SyncDatabases::class)->sync($this->server, $clickhouse);
    SSH::fake('["default", "", []]');
    app(SyncDatabaseUsers::class)->sync($this->server);
    $clickhouse->refresh()->update(['type_data' => []]);

    try {
        app(Uninstall::class)->uninstall($clickhouse);
        expect($allowed)->toBeTrue();
        $this->assertDatabaseMissing('services', ['id' => $clickhouse->id]);
        SSH::assertExecutedContains('purge -y clickhouse-server clickhouse-client clickhouse-common-static');
        SSH::assertExecutedContains('rm -f /etc/systemd/system/multi-user.target.wants/clickhouse-server.service');
        SSH::assertExecutedContains('systemctl daemon-reload');
    } catch (ValidationException $e) {
        expect($allowed)->toBeFalse()
            ->and($e->errors()['service'])->toBe(['You have database(s) on this service.']);
    }
})->with([
    'only system databases' => ["[\"INFORMATION_SCHEMA\"]\n[\"default\"]\n[\"information_schema\"]\n[\"system\"]", true],
    'a real database' => ["[\"default\"]\n[\"events\"]", false],
]);

test('cannot uninstall postgresql that owns a database backup', function () {
    SSH::fake();

    $postgresql = vitoPestUnitUninstallTestAddPostgresql();
    $database = Database::factory()->create([
        'server_id' => $this->server->id,
        'service_id' => $postgresql->id,
    ]);
    Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => StorageProvider::factory()->create(['user_id' => $this->user->id])->id,
    ]);
    $database->delete();

    try {
        app(Uninstall::class)->uninstall($postgresql);
        $this->fail('Expected a validation exception.');
    } catch (ValidationException $e) {
        expect($e->errors()['service'])->toContain('You have database backup(s) of this service.');
    }
});

test('cannot uninstall a database service that needs a sync', function () {
    SSH::fake();

    $postgresql = vitoPestUnitUninstallTestAddPostgresql(['needs_sync' => ['databases', 'users']]);

    try {
        app(Uninstall::class)->uninstall($postgresql);
        $this->fail('Expected a validation exception.');
    } catch (ValidationException $e) {
        expect($e->errors()['service'])->toBe(['Sync databases and database users before removing this service.']);
    }
});

test('a failed database service that needs a sync asks to be started first', function () {
    SSH::fake();

    $postgresql = vitoPestUnitUninstallTestAddPostgresql(['needs_sync' => ['databases', 'users']]);
    $postgresql->update(['status' => ServiceStatus::FAILED]);

    try {
        app(Uninstall::class)->uninstall($postgresql);
        $this->fail('Expected a validation exception.');
    } catch (ValidationException $e) {
        expect($e->errors()['service'])->toBe(['Start this service, then sync databases and database users before removing it.']);
    }
});

test('cannot uninstall wireguard when server is network member', function () {
    SSH::fake();
    $this->server->update(['status' => ServerStatus::READY]);

    app(CreateNetwork::class)->create($this->server->project, [
        'name' => 'wg-net',
        'type' => 'wireguard',
        'servers' => [$this->server->id],
    ]);

    $this->expectException(ValidationException::class);

    app(Uninstall::class)->uninstall($this->server->service('vpn'));
});

test('can uninstall wireguard when server is not a network member', function () {
    SSH::fake();

    $service = Service::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'wireguard',
        'type' => 'vpn',
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    app(Uninstall::class)->uninstall($service);

    $this->assertDatabaseMissing('services', ['id' => $service->id]);
});

test('cannot uninstall supervisor', function () {
    SSH::fake();

    Worker::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
    ]);

    $this->expectException(ValidationException::class);

    app(Uninstall::class)->uninstall($this->server->processManager());
});
