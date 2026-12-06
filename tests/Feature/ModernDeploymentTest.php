<?php

use App\Facades\SSH;
use App\SiteFeatures\ModernDeployment\Enable;
use App\SiteTypes\Laravel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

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
            'shared_resources' => ".env, storage/it's here ,,",
            'history' => 10,
        ])
        ->assertRedirect();

    $this->site->refresh();

    expect($this->site->type_data['modern_deployment'])->toBeTrue();
    expect($this->site->type_data['modern_deployment_history'])->toEqual('10');
    expect($this->site->type_data['modern_deployment_shared_resources'])->toEqual(['.env', "storage/it's here"]);
    SSH::assertExecutedContains('ln -sfn '.escapeshellarg($this->site->basePath()."/source/storage/it's here"));
    SSH::assertNotExecutedContains('&#039;');
});

test('modern deployment rejects unsafe shared resources', function (string $action, string|array $resources) {
    SSH::fake();

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => $action === 'configuration' ? ['modern_deployment' => true, 'modern_deployment_shared_resources' => ['.env']] : [],
    ]);

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => $action,
        ]), [
            'shared_resources' => $resources,
            'history' => 10,
        ])
        ->assertSessionHasErrors('shared_resources');

    SSH::assertNotExecutedContains('rm -rf');
})->with(['enable', 'configuration'])->with([
    'parent directory' => ['.env,../other-site'],
    'absolute path' => ['/etc'],
    'nested' => ['storage/logs,storage'],
    'root' => ['.env,/'],
    'current directory' => ['.env,.'],
    'current directory segment' => ['./storage,storage/logs'],
    'array' => [['storage']],
]);

test('disable modern deployment refuses unsafe stored shared resources', function () {
    SSH::fake();

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', 'storage/../storage'],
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

    SSH::assertNotExecutedContains('LAST_RELEASE_PATH');
    expect($this->site->fresh()->type_data['modern_deployment'])->toBeTrue();
});

test('disable modern deployment skips resources under a release symlink and restores shared symlinks afterwards', function () {
    SSH::fake();

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['storage/logs'],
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

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'LAST_RELEASE_PATH'));
    expect($script)->toContain('SOURCE_PATH='.escapeshellarg($this->site->basePath().'/source'))
        ->toContain('find '.escapeshellarg($this->site->basePath().'-tmp').' -type l');
    expect($script)->toContain('[ ! -L '.escapeshellarg($this->site->basePath().'-tmp/storage').' ]; then');
    expect(strpos($script, '[ -L "$LAST_RELEASE_PATH"/'.escapeshellarg('storage').' ]'))->not->toBeFalse()->toBeLessThan(strpos($script, 'mv $LAST_RELEASE_PATH'));
    expect(strpos($script, 'rm -rf '.escapeshellarg($this->site->basePath().'-tmp/storage/logs')))->not->toBeFalse()->toBeLessThan(strpos($script, 'mv "$TARGET" "$LINK"'));
});

test('modern deployment strips trailing slashes from shared resources', function () {
    expect(Enable::sharedResources([' storage/ ', '.env', '', '../x', '/etc']))->toBe(['storage', '.env']);
});

test('enabling modern deployment inherits restart workers and php fpm reload flags into pre flight', function () {
    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);

    $this->site->update([
        'type' => Laravel::id(),
    ]);
    $this->site->ensureDeploymentScriptsExist();
    $this->site->deploymentScript->update(['configs' => ['restart_workers' => true, 'reload_php_fpm' => false]]);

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
    expect($this->site->preFlightScript->shouldReloadPhpFpm())->toBeFalse();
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
            'modern_deployment_shared_resources' => ['storage/logs', '.env', "storage/it's here", '', 'storage'],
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

    SSH::assertExecutedContains('rm -rf '.escapeshellarg($this->site->basePath()."-tmp/storage/it's here"));
    SSH::assertExecutedContains('mv '.escapeshellarg($this->site->basePath()."/source/storage/it's here"));
    SSH::assertNotExecutedContains("-tmp/' ]");
    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'LAST_RELEASE_PATH'));
    expect(strpos($script, 'rm -rf '.escapeshellarg($this->site->basePath().'-tmp/storage')."\n"))->not->toBeFalse()->toBeLessThan(strpos($script, 'rm -rf '.escapeshellarg($this->site->basePath().'-tmp/storage/logs')));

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
