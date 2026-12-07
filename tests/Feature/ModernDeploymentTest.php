<?php

use App\Enums\DeploymentStatus;
use App\Facades\SSH;
use App\Models\Site;
use App\SiteTypes\Laravel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('enable modern deployment', function () {
    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([
        ], 201),
    ]);

    $this->site->update([
        'type' => Laravel::id(),
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'enable',
        ]), [
            'shared_resources' => '.env',
            'history' => 10,
        ])
        ->assertRedirect();

    $this->site->refresh();

    expect($this->site->type_data['modern_deployment'])->toBeTrue();
    expect($this->site->type_data['modern_deployment_history'])->toEqual('10');
    expect($this->site->type_data['modern_deployment_shared_resources'])->toEqual(['.env']);
});

test('enabling modern deployment inherits restart workers flag into pre flight', function () {
    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);

    $this->site->update([
        'type' => Laravel::id(),
    ]);
    $this->site->ensureDeploymentScriptsExist();
    $this->site->deploymentScript->update(['configs' => ['restart_workers' => true]]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'enable',
        ]), [
            'shared_resources' => '.env',
            'history' => 10,
        ])
        ->assertRedirect();

    $this->site->refresh();

    expect($this->site->preFlightScript)->not->toBeNull();
    expect($this->site->preFlightScript->shouldRestartWorkers())->toBeTrue();
    expect($this->site->deploymentScriptFor(true)->shouldRestartWorkers())->toBeTrue();
    expect($this->site->deploymentScriptFor(false)->shouldRestartWorkers())->toBeTrue();
});

test('disable modern deployment', function () {
    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([
        ], 201),
    ]);

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env'],
        ],
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'disable',
        ]))
        ->assertRedirect();

    $this->site->refresh();

    expect($this->site->type_data['modern_deployment'] ?? false)->toBeFalse();
    $this->assertArrayNotHasKey('modern_deployment_history', $this->site->type_data);
    $this->assertArrayNotHasKey('modern_deployment_shared_resources', $this->site->type_data);
});

test('configure modern deployment', function () {
    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env'],
        ],
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'configuration',
        ]), [
            'shared_resources' => '.env,.env.local',
            'history' => 5,
        ])
        ->assertRedirect();

    $this->site->refresh();

    expect($this->site->type_data['modern_deployment'])->toBeTrue();
    expect($this->site->type_data['modern_deployment_history'])->toEqual('5');
    expect($this->site->type_data['modern_deployment_shared_resources'])->toEqual(['.env', '.env.local']);
});

test('modern deployment links shared resources without pulling the source checkout', function () {
    SSH::fake();
    Sanctum::actingAs($this->user, ['read', 'write']);
    Carbon::setTestNow('2026-12-06 10:00:00');
    Http::fake(['https://api.github.com/repos/*' => Http::response([])]);

    $this->site->update([
        'type' => Laravel::id(),
        'path' => '/home/vito/vito.test/current',
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', ' storage', ''],
        ],
    ]);
    $this->site->deploymentScript->update(['content' => 'echo deploy']);

    $this->postJson(route('api.projects.servers.sites.deployments.store', [
        'project' => $this->server->project,
        'server' => $this->server,
        'site' => $this->site,
    ]))->assertSuccessful();

    $this->assertDatabaseHas('deployments', ['site_id' => $this->site->id, 'status' => DeploymentStatus::FINISHED]);
    SSH::assertExecutedContains("ln -sfn '/home/vito/vito.test/source/.env' '/home/vito/vito.test/releases/20261206100000/.env'");
    SSH::assertExecutedContains("ln -sfn '/home/vito/vito.test/source/storage' '/home/vito/vito.test/releases/20261206100000/storage'");
    SSH::assertExecutedContains("mv '/home/vito/vito.test/releases/20261206100000/storage' '/home/vito/vito.test/source/storage'");
    SSH::assertNotExecutedContains('git pull');
    SSH::assertNotExecutedContains('git stash');
    SSH::assertNotExecutedContains('git clean');
});

test('modern deployment fails before cloning when a stored shared resource is not inside the site', function () {
    SSH::fake();
    Sanctum::actingAs($this->user, ['read', 'write']);
    Http::fake(['https://api.github.com/repos/*' => Http::response([])]);

    $this->site->update([
        'type' => Laravel::id(),
        'path' => '/home/vito/vito.test/current',
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', 'cache/../storage'],
        ],
    ]);

    $this->postJson(route('api.projects.servers.sites.deployments.store', [
        'project' => $this->server->project,
        'server' => $this->server,
        'site' => $this->site,
    ]))->assertSuccessful();

    $this->assertDatabaseHas('deployments', ['site_id' => $this->site->id, 'status' => DeploymentStatus::FAILED]);
    SSH::assertNotExecutedContains('git clone');
});

test('disable modern deployment checks the active release before moving it and restores only existing resources', function () {
    SSH::fake();

    $this->site->update([
        'type' => Laravel::id(),
        'path' => '/home/vito/vito.test/current',
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', 'storage'],
        ],
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'disable',
        ]))
        ->assertRedirect();

    $commands = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'RELEASE_PATH'));
    expect($commands)->not->toBeNull()
        ->and($commands)->toContain("if [ -L '/home/vito/vito.test/current' ] && [ -d '/home/vito/vito.test/current' ]; then")
        ->and($commands)->toContain("elif [ -d '/home/vito/vito.test-tmp' ]; then")
        ->and($commands)->toContain("if [ -e '/home/vito/vito.test/source/storage' ] || [ -L '/home/vito/vito.test/source/storage' ]; then")
        ->and($commands)->toContain("mv '/home/vito/vito.test/source/.env' \"\$RELEASE_PATH\"/'.env'")
        ->and($commands)->not->toContain('unlink')
        ->and($commands)->not->toContain('git clean')
        ->and(strpos($commands, "mv '/home/vito/vito.test/source/storage'"))->toBeLessThan(strpos($commands, 'mv "$RELEASE_PATH" \'/home/vito/vito.test-tmp\''));

    expect($this->site->refresh()->path)->toBe('/home/vito/vito.test');
});

test('modern deployment shared resources are trimmed and must stay inside the site', function (string $input, ?array $expected) {
    SSH::fake();

    $this->site->update(['type' => Laravel::id()]);

    $response = $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'enable',
        ]), [
            'shared_resources' => $input,
            'history' => 10,
        ]);

    $this->site->refresh();

    if ($expected === null) {
        $response->assertSessionHasErrors('shared_resources');
        expect($this->site->modernDeploymentEnabled())->toBeFalse();
        expect(SSH::getExecutedCommands())->toBe([]);

        return;
    }

    $response->assertSessionHasNoErrors();
    expect($this->site->type_data['modern_deployment_shared_resources'])->toBe($expected);
})->with([
    'spaces and empty entries' => ['.env, storage , ,public/uploads', ['.env', 'storage', 'public/uploads']],
    'leading dot slash and trailing slash' => ['./storage/,public/uploads/', ['storage', 'public/uploads']],
    'empty' => ['', []],
    'dot and double slash segments' => ['public/./uploads,a//b', ['public/uploads', 'a/b']],
    'nested and duplicate entries' => ['storage/logs,storage,.env,.env', ['storage', '.env']],
    'root only' => ['.env,/', null],
    'dot slash only' => ['.env,./', null],
    'invalid entry under a valid one' => ['storage,storage/../outside', null],
    'parent directory' => ['.env,../shared', null],
    'current directory' => ['.env,.', null],
    'absolute path' => ['/etc/passwd', null],
    'shell characters' => ['storage;rm -rf ~', null],
]);

test('stored shared resources are normalised before they reach the server', function () {
    $site = new Site(['type_data' => ['modern_deployment_shared_resources' => ['.env', ' storage', '', 'a/./b', './public/uploads/', 'storage/logs']]]);

    expect($site->modernDeploymentSharedResources())->toBe(['.env', 'storage', 'a/b', 'public/uploads']);
});

test('disable modern deployment refuses stored shared resources that are not inside the site', function (array $stored) {
    SSH::fake();

    $this->site->update([
        'type' => Laravel::id(),
        'path' => '/home/vito/vito.test/current',
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => $stored,
        ],
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'disable',
        ]))
        ->assertSessionHasErrors('shared_resources');

    expect(SSH::getExecutedCommands())->toBe([]);
    expect($this->site->refresh()->modernDeploymentEnabled())->toBeTrue();
})->with([
    'parent directory' => [['.env', 'cache/../storage']],
    'invalid entry under a valid one' => [['storage', 'storage/../outside']],
]);
