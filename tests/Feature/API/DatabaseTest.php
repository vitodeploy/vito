<?php

use App\Enums\DatabaseStatus;
use App\Facades\SSH;
use App\Models\Database;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('create database', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake();

    $this->json('POST', route('api.projects.servers.databases.create', [
        'project' => $this->server->project,
        'server' => $this->server,
    ]), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ])
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => 'database',
            'status' => DatabaseStatus::READY,
        ]);
});

test('show database', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    /** @var Database $database */
    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->json('GET', route('api.projects.servers.databases.show', [
        'project' => $this->server->project,
        'server' => $this->server,
        'database' => $database,
    ]))
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => $database->name,
        ]);
});

test('see databases list', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    /** @var Database $database */
    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->json('GET', route('api.projects.servers.databases', [
        'project' => $this->server->project,
        'server' => $this->server,
    ]))
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => $database->name,
        ]);
});

test('delete database', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake();

    /** @var Database $database */
    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->json('DELETE', route('api.projects.servers.databases.delete', [
        'project' => $this->server->project,
        'server' => $this->server,
        'database' => $database,
    ]))
        ->assertSuccessful()
        ->assertNoContent();
});

test('create database rejects a database service of another server', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake();

    $otherServer = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->server->project_id,
    ]);
    $otherService = $this->server->database()->replicate();
    $otherService->server_id = $otherServer->id;
    $otherService->save();

    $this->json('POST', route('api.projects.servers.databases.create', [
        'project' => $this->server->project,
        'server' => $this->server,
    ]), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'service_id' => $otherService->id,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('service_id');

    $this->assertDatabaseMissing('databases', ['name' => 'database']);
});

test('databases list exposes the owning service', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    $database = Database::factory()->create(['server_id' => $this->server]);

    $this->json('GET', route('api.projects.servers.databases', [
        'project' => $this->server->project,
        'server' => $this->server,
    ]))
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => $database->name,
            'service_id' => $this->server->database()->id,
            'service_name' => 'mysql',
        ]);
});

test('create database rejects a new user without a valid password before it changes anything', function (array $input) {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake();

    $this->json('POST', route('api.projects.servers.databases.create', [
        'project' => $this->server->project,
        'server' => $this->server,
    ]), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'username' => 'app',
        ...$input,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    $this->assertDatabaseMissing('databases', ['name' => 'database']);
    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([
    'missing' => [[]],
    'too short' => [['password' => 'short']],
]);
