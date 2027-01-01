<?php

use App\Enums\DeploymentStatus;
use App\Facades\SSH;
use App\Jobs\Site\DeployJob;
use App\Models\Deployment;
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

    expect(SSH::getExecutedCommands())->toBe([]);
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

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'RELEASE_PATH'));
    expect($script)->toContain('SOURCE_PATH='.escapeshellarg($this->site->basePath().'/source'))
        ->toContain('find "$RELEASE_PATH" -type l');
    expect($script)->toContain('[ ! -L "$RELEASE_PATH"/'.escapeshellarg('storage').' ]; then');
    expect(strpos($script, '[ -L "$RELEASE_PATH"/'.escapeshellarg('storage').' ]'))->not->toBeFalse()->toBeLessThan(strpos($script, 'rm -rf "$RELEASE_PATH"/'.escapeshellarg('storage/logs')));
    expect(strpos($script, 'rm -rf "$RELEASE_PATH"/'.escapeshellarg('storage/logs')))->not->toBeFalse()->toBeLessThan(strpos($script, 'mv "$TARGET" "$LINK"'));
    expect(strpos($script, 'mv "$TARGET" "$LINK"'))->toBeLessThan(strpos($script, 'mv "$RELEASE_PATH" '.escapeshellarg($this->site->basePath().'-tmp')));
});

test('modern deployment strips trailing slashes from shared resources', function () {
    expect(Site::parseSharedResources(' storage/ ,.env,,storage/logs'))->toBe(['storage', '.env']);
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
            'modern_deployment_shared_resources' => ['storage/logs', '.env', "it's here", '', 'storage'],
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

    SSH::assertExecutedContains('rm -rf "$RELEASE_PATH"/'.escapeshellarg("it's here"));
    SSH::assertExecutedContains('mv '.escapeshellarg($this->site->basePath()."/source/it's here"));
    SSH::assertExecutedContains('rm -rf "$RELEASE_PATH"/'.escapeshellarg('storage')."\n");
    SSH::assertNotExecutedContains("'storage/logs'");
    SSH::assertNotExecutedContains("/' ]");
    SSH::assertExecutedContains('rm -f "$RELEASE_PATH"/.vito-assets');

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

test('modern deployment is refused before cloning when a stored shared resource is not inside the site', function () {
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
    ]))->assertUnprocessable()->assertJsonValidationErrors('shared_resources');

    $this->assertDatabaseMissing('deployments', ['site_id' => $this->site->id]);
    expect(SSH::getExecutedCommands())->toBe([]);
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
        ->and($commands)->toContain("if { [ -e '/home/vito/vito.test/source/storage' ] || [ -L '/home/vito/vito.test/source/storage' ]; }; then")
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
    'duplicate entries' => ['storage,.env,.env', ['storage', '.env']],
    'nested entries' => ['storage/logs,storage,.env', null],
    'root only' => ['.env,/', null],
    'dot slash only' => ['.env,./', null],
    'invalid entry under a valid one' => ['storage,storage/../outside', null],
    'parent directory' => ['.env,../shared', null],
    'current directory' => ['.env,.', null],
    'absolute path' => ['/etc/passwd', null],
    'shell characters' => ["storage;rm -rf ~,it's here", ['storage;rm -rf ~', "it's here"]],
    'control characters' => ["storage\nlogs", null],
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

test('modern deployment carries the assets of the previous releases into the new release before switching', function () {
    SSH::fake();
    Http::fake(['https://api.github.com/repos/*' => Http::response(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'm']])]);

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', 'storage'],
        ],
    ]);
    $this->site->ensureDeploymentScriptsExist();

    $base = $this->site->basePath();
    Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => '20260101000000', 'status' => DeploymentStatus::FINISHED]);
    Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => '20260102000000', 'status' => DeploymentStatus::FAILED]);
    $new = Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => '20260103000000', 'status' => DeploymentStatus::DEPLOYING]);

    (new DeployJob($new))->handle();

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'NEW_ASSETS='));
    expect($script)->not->toBeNull()
        ->toContain('NEW_ASSETS='.escapeshellarg($base.'/releases/20260103000000/public/build'))
        ->toContain("find . '(' -type f -o -type l ')' ! -path ./manifest.json ! -path ./.vite/manifest.json -print0) > ".escapeshellarg($base.'/releases/20260103000000/.vito-assets'))
        ->toContain('if [ -d '.escapeshellarg($base.'/releases/initial/public/build').' ]; then')
        ->toContain('if [ -d '.escapeshellarg($base.'/releases/20260101000000/public/build').' ]; then')
        ->toContain('--files-from='.escapeshellarg($base.'/releases/20260101000000/.vito-assets'))
        ->toContain('rsync -a --ignore-existing --exclude=/manifest.json --exclude=/.vite/manifest.json '.escapeshellarg($base.'/releases/initial/public/build/').' "$NEW_ASSETS"/')
        ->not->toContain('releases/20260102000000')
        ->not->toContain('if [ -d '.escapeshellarg($base.'/releases/20260103000000/public/build').' ]; then')
        ->not->toContain('--delete');
    expect(strpos($script, '> '.escapeshellarg($base.'/releases/20260103000000/.vito-assets')))->toBeLessThan(strpos($script, 'rsync'));
    expect(strpos(implode("\n", SSH::getExecutedCommands()), 'NEW_ASSETS='))
        ->toBeLessThan(strpos(implode("\n", SSH::getExecutedCommands()), "ln -sfn -- '".$base.'/releases/20260103000000'));
});

test('modern deployment carries the assets after the pre flight script and before switching the release', function () {
    SSH::fake();
    Http::fake(['https://api.github.com/repos/*' => Http::response(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'm']])]);

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env'],
        ],
    ]);
    $this->site->ensureDeploymentScriptsExist();
    $this->site->buildScript->update(['content' => 'echo vito-build-script']);
    $this->site->preFlightScript->update(['content' => 'echo vito-pre-flight-script']);

    $new = Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => '20260103000000', 'status' => DeploymentStatus::DEPLOYING]);

    (new DeployJob($new))->handle();

    $commands = collect(SSH::getExecutedCommands());
    $positions = collect([
        'vito-build-script',
        "'.env linked'",
        'vito-pre-flight-script',
        'NEW_ASSETS=',
        "ln -sfn -- '".$this->site->basePath().'/releases/20260103000000',
    ])->map(fn (string $needle): int|false => $commands->search(fn (string $command): bool => str_contains($command, $needle)));

    expect($positions->all())->each->toBeInt()
        ->and($positions->all())->toBe($positions->sort()->values()->all());
});

test('modern deployment carries the newest release first and the initial release last', function () {
    SSH::fake();
    Http::fake(['https://api.github.com/repos/*' => Http::response(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'm']])]);

    $this->site->update([
        'type' => Laravel::id(),
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env'],
        ],
    ]);
    $this->site->ensureDeploymentScriptsExist();

    foreach (['20260101000000', '20260102000000'] as $release) {
        Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => $release, 'status' => DeploymentStatus::FINISHED]);
    }
    $new = Deployment::factory()->create(['site_id' => $this->site->id, 'deployment_script_id' => $this->site->preFlightScript->id, 'release' => '20260103000000', 'status' => DeploymentStatus::DEPLOYING]);

    (new DeployJob($new))->handle();

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'NEW_ASSETS='));
    preg_match_all('/Assets of release (\w+) carried over/', $script, $matches);

    expect($matches[1])->toBe(['20260102000000', '20260101000000', 'initial']);
});

test('enabling modern deployment clears the cached files of the application before activating the release', function () {
    SSH::fake();
    Http::fake(['https://api.github.com/repos/*' => Http::response([], 201)]);

    $this->site->update(['type' => Laravel::id()]);
    $base = $this->site->basePath();

    $this->actingAs($this->user)
        ->post(route('site-features.action', [
            'server' => $this->server,
            'site' => $this->site,
            'feature' => 'modern-deployment',
            'action' => 'enable',
        ]), [
            'shared_resources' => '.env,storage',
            'history' => 10,
        ])
        ->assertRedirect();

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'releases/initial'));
    $clear = 'rm -f '.escapeshellarg($base.'/releases/initial/bootstrap/cache').'/*.php';

    expect($script)->toContain($clear);
    expect(strpos($script, 'rsync -a'))->toBeLessThan(strpos($script, $clear));
    expect(strpos($script, $clear))->toBeLessThan(strpos($script, 'ln -sfn '.$base.'/releases/initial '.$base.'/current'));
});

test('disabling modern deployment clears the cached files of the application before moving the release', function () {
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

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'RELEASE_PATH'));
    $clear = '"$RELEASE_PATH"/bootstrap/cache/*.php';

    expect($script)->toContain($clear);
    expect(strpos($script, $clear))->toBeLessThan(strpos($script, 'mv "$RELEASE_PATH" \'/home/vito/vito.test-tmp\''));
});
