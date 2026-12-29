<?php

use App\Enums\ServiceStatus;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('migration backfills service ids and keeps a single default database service', function () {
    $mysql = $this->server->database();
    $postgresql = $this->server->services()->create([
        'type' => 'database',
        'name' => 'postgresql',
        'version' => '17',
        'status' => ServiceStatus::READY,
        'is_default' => 1,
        'type_data' => ['defaultCharset' => 'UTF8'],
    ]);
    $failed = $this->server->services()->create([
        'type' => 'database',
        'name' => 'mariadb',
        'version' => '11.4',
        'status' => ServiceStatus::INSTALLATION_FAILED,
        'is_default' => 1,
    ]);
    $broken = $this->server->services()->create([
        'type' => 'database',
        'name' => 'mysql',
        'version' => '9.7',
        'status' => ServiceStatus::FAILED,
        'is_default' => 0,
    ]);
    $disabled = $this->server->services()->create([
        'type' => 'database',
        'name' => 'mariadb',
        'version' => '10.11',
        'status' => ServiceStatus::DISABLED,
        'is_default' => 0,
    ]);
    $installing = $this->server->services()->create([
        'type' => 'database',
        'name' => 'mariadb',
        'version' => '11.8',
        'status' => ServiceStatus::INSTALLING,
        'is_default' => 0,
    ]);
    $otherServer = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->user->current_project_id]);

    $migration = vitoPestFeatureDatabaseServiceMigrationTestMigration();
    $migration->down();

    DB::table('databases')->insert([
        ['server_id' => $this->server->id, 'name' => 'app', 'status' => 'ready', 'deleted_at' => null],
        ['server_id' => $this->server->id, 'name' => 'old', 'status' => 'ready', 'deleted_at' => now()],
        ['server_id' => $otherServer->id, 'name' => 'orphan', 'status' => 'ready', 'deleted_at' => null],
    ]);
    DB::table('database_users')->insert([
        'server_id' => $this->server->id,
        'username' => 'app',
        'password' => encrypt('password'),
        'databases' => '[]',
        'host' => '%',
    ]);

    $migration->up();

    expect(DB::table('databases')->where('server_id', $this->server->id)->pluck('service_id')->unique()->all())->toBe([$mysql->id])
        ->and(DB::table('databases')->where('name', 'orphan')->value('service_id'))->toBeNull()
        ->and(DB::table('database_users')->where('username', 'app')->value('service_id'))->toBe($mysql->id)
        ->and($mysql->refresh()->is_default)->toBeTrue()
        ->and($postgresql->refresh()->is_default)->toBeFalse()
        ->and($failed->refresh()->is_default)->toBeFalse()
        ->and($mysql->type_data)->not->toHaveKey('needs_sync')
        ->and($postgresql->type_data)->toBe(['defaultCharset' => 'UTF8', 'needs_sync' => ['databases', 'users']])
        ->and($failed->type_data)->toBeNull()
        ->and($broken->refresh()->type_data)->toBe(['needs_sync' => ['databases', 'users']])
        ->and($disabled->refresh()->type_data)->toBe(['needs_sync' => ['databases', 'users']])
        ->and($installing->refresh()->type_data)->toBeNull();
});

function vitoPestFeatureDatabaseServiceMigrationTestMigration(): object
{
    $paths = glob(database_path('migrations/*_add_service_id_to_databases.php')) ?: [];
    test()->assertNotEmpty($paths, 'Database service migration not found.');

    return require $paths[0];
}
