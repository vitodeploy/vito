<?php

use App\Enums\OperatingSystem;
use App\Facades\SSH;
use App\ServerProviders\Custom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('get servers', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->json('GET', route('api.projects.servers', [
        'project' => $this->user->current_project_id,
    ]))
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => $this->server->name,
        ]);
});

test('get server', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->json('GET', route('api.projects.servers.show', [
        'project' => $this->user->current_project_id,
        'server' => $this->server,
    ]))
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => $this->server->name,
        ]);
});

test('create server', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake('user_not_found');

    $this->json('POST', route('api.projects.servers.create', [
        'project' => $this->user->current_project_id,
    ]), [
        'provider' => Custom::id(),
        'name' => 'test',
        'ip' => '1.1.1.1',
        'port' => '22',
        'os' => OperatingSystem::UBUNTU22->value,
        'services' => [],
    ])
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => 'test',
        ]);
});

test('delete server', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    SSH::fake();

    $this->json('DELETE', route('api.projects.servers.delete', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]))
        ->assertNoContent();
});

test('reboot server', function () {
    SSH::fake();

    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->json('POST', route('api.projects.servers.reboot', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]))
        ->assertNoContent();
});

test('upgrade server', function () {
    SSH::fake('Available updates:0');

    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->json('POST', route('api.projects.servers.upgrade', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]))
        ->assertNoContent();
});

test('upgrade server never installs kernel updates or restarts the server', function () {
    $this->server->jsonUpdate('feature_data', 'package_updates', [
        'packages' => [
            ['name' => 'linux-generic', 'current' => '6.8.0.49', 'candidate' => '6.8.0.50', 'security' => false, 'kind' => 'kernel'],
        ],
        'approved' => [],
        'kernel_approved' => true,
        'notified' => [],
    ]);
    SSH::fake("VITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nPackages upgraded:1\nKernel upgraded:0\nReboot required:1\nAvailable updates:0\nKernel updates:1\nPackages classified:1");

    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->json('POST', route('api.projects.servers.upgrade', [
        'project' => $this->server->project_id,
        'server' => $this->server->id,
    ]))
        ->assertNoContent();

    SSH::assertNotExecutedContains('vito_current_pins \'linux-generic');
    SSH::assertNotExecutedContains('sudo reboot');
    expect($this->server->refresh()->kernelUpdatesApproved())->toBeTrue();
});
