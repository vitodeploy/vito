<?php

use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Facades\SSH;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Models\Workflow;
use App\WorkflowActions\Database\CreateDatabase;
use App\WorkflowActions\Database\CreateDatabaseUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function vitoPestFeatureDatabaseActionTestAddPostgresql(): Service
{
    return test()->server->services()->create([
        'type' => 'database',
        'name' => 'postgresql',
        'version' => '17',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
        'type_data' => [
            'charsets' => ['UTF8' => ['default' => null, 'list' => ['C', 'C.utf8', 'POSIX']]],
            'defaultCharset' => 'UTF8',
        ],
    ]);
}

function vitoPestFeatureDatabaseActionTestWorkflow(): Workflow
{
    return Workflow::factory()->create([
        'user_id' => test()->user->id,
        'project_id' => test()->user->current_project_id,
    ]);
}

test('create database action targets the chosen database service and fills its defaults', function () {
    SSH::fake();
    $postgresql = vitoPestFeatureDatabaseActionTestAddPostgresql();

    $result = (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $postgresql->id,
        'name' => 'pg_app',
        'charset' => '',
        'collation' => '',
    ]);

    SSH::assertExecutedContains('sudo -u postgres psql');
    expect($result['used_database_service_id'])->toBe($postgresql->id);
    $this->assertDatabaseHas('databases', [
        'name' => 'pg_app',
        'service_id' => $postgresql->id,
        'charset' => 'UTF8',
        'collation' => 'C.utf8',
    ]);
});

test('create database action needs no charset on clickhouse', function () {
    SSH::fake();
    $clickhouse = $this->server->services()->create([
        'type' => 'database', 'name' => 'clickhouse', 'version' => '26.8', 'status' => ServiceStatus::READY, 'is_default' => 0,
    ]);

    (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $clickhouse->id,
        'name' => 'events',
    ]);

    $this->assertDatabaseHas('databases', ['name' => 'events', 'service_id' => $clickhouse->id, 'charset' => null, 'collation' => null]);
});

test('create database action prefers utf8mb4 on mysql when charset is empty', function () {
    SSH::fake();
    $this->server->database()->update(['type_data' => [
        'charsets' => [
            'utf8mb3' => ['default' => 'utf8mb3_general_ci', 'list' => ['utf8mb3_general_ci']],
            'utf8mb4' => ['default' => 'utf8mb4_0900_ai_ci', 'list' => ['utf8mb4_0900_ai_ci']],
        ],
        'defaultCharset' => 'utf8mb3',
    ]]);

    (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'name' => 'my_app',
    ]);

    $this->assertDatabaseHas('databases', [
        'name' => 'my_app',
        'service_id' => $this->server->database()->id,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_0900_ai_ci',
    ]);
});

test('create database action uses the default database service without a choice', function (mixed $databaseServiceId) {
    SSH::fake();
    vitoPestFeatureDatabaseActionTestAddPostgresql();

    $result = (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $databaseServiceId,
        'name' => 'my_app',
        'charset' => 'utf8mb3',
        'collation' => 'utf8mb3_general_ci',
    ]);

    SSH::assertExecutedContains('CREATE DATABASE IF NOT EXISTS `my_app`');
    expect($result['used_database_service_id'])->toBe($this->server->database()->id);
})->with([null, '']);

test('create database action ignores a service id inherited from a previous step', function () {
    SSH::fake();
    vitoPestFeatureDatabaseActionTestAddPostgresql();
    $redis = $this->server->memoryDatabase();

    $result = (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'service_id' => $redis->id,
        'name' => 'my_app',
    ]);

    expect($result['used_database_service_id'])->toBe($this->server->database()->id);
});

test('create database action falls back to the next installed database service', function () {
    SSH::fake();
    $postgresql = vitoPestFeatureDatabaseActionTestAddPostgresql();
    $this->server->database()->delete();

    $result = (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'name' => 'pg_app',
    ]);

    expect($result['used_database_service_id'])->toBe($postgresql->id);
    $this->assertDatabaseHas('databases', ['name' => 'pg_app', 'service_id' => $postgresql->id, 'charset' => 'UTF8']);
});

test('create database action rejects a database service of another server', function () {
    SSH::fake();
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    $service = $this->server->database()->replicate();
    $service->server_id = $other->id;
    $service->save();

    expect(fn () => (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $service->id,
        'name' => 'my_app',
    ]))->toThrow(ValidationException::class);

    $this->assertDatabaseMissing('databases', ['name' => 'my_app']);
});

test('a database user step on the same server without a choice uses the default service', function () {
    SSH::fake();
    $postgresql = vitoPestFeatureDatabaseActionTestAddPostgresql();
    $workflow = vitoPestFeatureDatabaseActionTestWorkflow();

    $first = (new CreateDatabase($this->user, $workflow))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $postgresql->id,
        'name' => 'pg_app',
    ]);
    $second = (new CreateDatabaseUser($this->user, $workflow))->run([
        ...$first,
        'username' => 'app_user',
        'password' => 'password',
    ]);

    expect($first['used_database_service_id'])->toBe($postgresql->id)
        ->and($second['used_database_service_id'])->toBe($this->server->database()->id);
    $this->assertDatabaseHas('database_users', ['username' => 'app_user', 'service_id' => $this->server->database()->id]);

    $executed = count(SSH::getExecutedCommands());
    expect(fn () => (new CreateDatabaseUser($this->user, $workflow))->run([
        ...$first,
        'username' => 'linked_user',
        'password' => 'password',
        'databases' => ['pg_app'],
    ]))->toThrow(ValidationException::class);
    $this->assertDatabaseMissing('database_users', ['username' => 'linked_user']);
    expect(SSH::getExecutedCommands())->toHaveCount($executed);
});

test('a database user step on another server ignores the database service of the previous step', function () {
    SSH::fake();
    $postgresql = vitoPestFeatureDatabaseActionTestAddPostgresql();
    $workflow = vitoPestFeatureDatabaseActionTestWorkflow();
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    $otherService = $other->services()->create(['type' => 'database', 'name' => 'mysql', 'version' => '8.4', 'status' => ServiceStatus::READY]);

    $first = (new CreateDatabase($this->user, $workflow))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $postgresql->id,
        'name' => 'pg_app',
    ]);
    $second = (new CreateDatabaseUser($this->user, $workflow))->run([
        ...$first,
        'server_id' => $other->id,
        'username' => 'other_user',
        'password' => 'password',
    ]);

    expect($second['used_database_service_id'])->toBe($otherService->id);
    $this->assertDatabaseHas('database_users', ['server_id' => $other->id, 'username' => 'other_user', 'service_id' => $otherService->id]);
});

test('create database user action targets the chosen database service', function () {
    SSH::fake();
    $postgresql = vitoPestFeatureDatabaseActionTestAddPostgresql();

    $result = (new CreateDatabaseUser($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'database_service_id' => $postgresql->id,
        'username' => 'pg_user',
        'password' => 'password',
    ]);

    expect($result['used_database_service_id'])->toBe($postgresql->id);
    $this->assertDatabaseHas('database_users', ['username' => 'pg_user', 'service_id' => $postgresql->id]);
});

test('database actions reject a foreign server', function (string $action) {
    SSH::fake();
    $otherUser = User::factory()->create();
    $otherProject = Project::factory()->create();
    $otherProject->users()->create(['user_id' => $otherUser->id, 'role' => UserRole::OWNER]);
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id, 'project_id' => $otherProject->id]);

    $this->expectException(AuthorizationException::class);

    (new $action($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $otherServer->id,
        'name' => 'my_app',
        'username' => 'my_user',
        'password' => 'password',
    ]);
})->with([CreateDatabase::class, CreateDatabaseUser::class]);

test('create database action rejects a new user without a valid password before it changes anything', function (array $input) {
    SSH::fake();

    expect(fn () => (new CreateDatabase($this->user, vitoPestFeatureDatabaseActionTestWorkflow()))->run([
        'server_id' => $this->server->id,
        'name' => 'my_app',
        'username' => 'app',
        ...$input,
    ]))->toThrow(ValidationException::class);

    $this->assertDatabaseMissing('databases', ['name' => 'my_app']);
    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([
    'missing' => [[]],
    'too short' => [['password' => 'short']],
]);
