<?php

use App\Actions\Site\GetEnv;
use App\Actions\Site\PrepareLaravelRustSite;
use App\Actions\Site\UpdateEnv;
use App\Actions\Worker\InstallWorker;
use App\Enums\DeploymentStatus;
use App\Enums\WorkerStatus;
use App\Events\SocketEvent;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Helpers\ComponentVariables;
use App\Helpers\SSH as SSHHelper;
use App\Jobs\Site\DeployJob;
use App\Jobs\Site\RollbackJob;
use App\Jobs\Worker\ManageJob;
use App\Models\Application;
use App\Models\Component;
use App\Models\ComponentCapability;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\HostedDomain;
use App\Models\Site;
use App\Models\Worker;
use App\RuntimePresets\LaravelRust;
use App\SSH\OS\Git;
use App\SSH\OS\OS;
use App\Support\RepositoryFiles;
use App\Support\Testing\SSHFake;
use App\Tooling\SiteToolingState;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    SSH::fake('');
    Http::fake();
    Queue::fake();
    Event::fake([SocketEvent::class]);
    $this->rustSite = Site::factory()->create([
        'server_id' => $this->server->id, 'type' => 'laravel-rust', 'user' => 'rustapp',
        'domain' => 'rust.test', 'path' => '/home/rustapp/rust.test', 'port' => 8500,
        'type_data' => ['rust_version' => '1.99', 'node_version' => '24'],
    ]);
});

test('laravel rust detects the pinned official manifest and offers only compatible toolchains', function () {
    $manifest = file_get_contents(base_path('tests/Fixtures/laravel-rust/Cargo.toml'));
    $files = new RepositoryFiles(fn (string $path): ?string => $path === 'Cargo.toml' ? $manifest : null);
    expect((new LaravelRust)->detect($files))->toBe(['1.99']);
    $descriptor = collect($this->actingAs($this->user)->getJson('/bootstrap')->assertSuccessful()->json('configs.application.runtimes'))->firstWhere('id', 'laravel-rust');
    expect($descriptor['versions'])->toBe(['1.99'])
        ->and($descriptor['web_mode'])->toBe('proxy')
        ->and($descriptor['required_services'])->toBe(['webserver', 'process_manager']);
});

test('laravel rust ignores absent malformed and unrelated cargo dependencies', function (?string $manifest) {
    $files = new RepositoryFiles(fn (string $path): ?string => $path === 'Cargo.toml' ? $manifest : null);
    expect((new LaravelRust)->detect($files))->toBeNull();
})->with([
    null, '', '[package]', "[package]\nname = \"app\"\n[dependencies]\nserde = \"1\"",
    "[package]\nname = \"app\"\n[dev-dependencies]\nlaravel-rust = \"0.1\"",
    "[package]\nname = \"app\"\n[dependencies]\n# laravel-rust = \"0.1\"",
    "[package]\nname = \"app\"\n[dependencies]\nlaravel-rust = { version = \"0.1\"",
    "[package]\nname = \"app\"\n[dependencies]\nlaravel-rust = { version = \"0.1\", invalid }",
    "[package]\nname = \"app\"\n[dependencies]\nlaravel-rust = \"\"",
    "[package]\nname = \"app\"\n[dependencies]\nlaravel-rust = { package = \"serde\", version = \"1\" }",
    "[package]\nname = \"app\"\n[dependencies.laravel-rust]\npackage = \"serde\"\nversion = \"1\"",
]);

test('laravel rust detects string and table dependency forms', function (string $dependency) {
    $manifest = "[package]\nname = \"renamed-app\"\n".$dependency;
    expect((new LaravelRust)->detect(new RepositoryFiles(fn (string $path): ?string => $path === 'Cargo.toml' ? $manifest : null)))->toBe(['1.99']);
})->with([
    "[dependencies]\nlaravel-rust = '0.1'",
    "[dependencies.laravel-rust]\nversion = \"0.1\"",
    "[dependencies]\nframework = { version = '0.1', package = 'laravel-rust' }",
    "[dependencies.framework]\nversion = '0.1'\npackage = 'laravel-rust'",
]);

test('laravel rust generates secret keys and preserves imported keys', function () {
    $preset = new LaravelRust;
    $generated = $preset->defaultVariables(new Environment, []);
    $key = 'base64:'.base64_encode(str_repeat('x', 32));
    expect(strlen(base64_decode(substr($generated['APP_KEY']['value'], 7), true)))->toBe(32)
        ->and($generated['APP_KEY']['is_secret'])->toBeTrue()
        ->and($preset->defaultVariables(new Environment, ['app_key' => $key])['APP_KEY']['value'])->toBe($key)
        ->and(Validator::make(['app_key' => $key], $preset->creationRules())->passes())->toBeTrue()
        ->and(Validator::make(['app_key' => 'short'], $preset->creationRules())->passes())->toBeFalse()
        ->and($preset->sharedPaths())->toBe(['storage'])
        ->and($preset->schedulerCommand())->toBe('./.vito/bin/app schedule:run');
});

test('laravel rust site installation seeds release scripts and persistent resources once', function () {
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $site = $this->rustSite->fresh();
    expect($site->modernDeploymentEnabled())->toBeTrue()
        ->and($site->path)->toBe('/home/rustapp/rust.test/current')
        ->and($site->resolveEnvPath())->toBe('/home/rustapp/rust.test/source/.env')
        ->and($site->env_variables)->toContain('APP_KEY');
    $this->assertDatabaseHas('deployment_scripts', ['site_id' => $site->id, 'name' => 'build', 'content' => (new LaravelRust)->defaultScripts()['build']]);
    $this->assertDatabaseHas('deployment_scripts', ['site_id' => $site->id, 'name' => 'pre-flight', 'content' => "./.vito/bin/app migrate --force --no-interaction\n"]);
    SSH::assertExecutedContains('/source/storage');
    $site->buildScript->update(['content' => 'custom build']);
    app(PrepareLaravelRustSite::class)->handle($site);
    expect($site->fresh()->buildScript->content)->toBe('custom build');
});

test('laravel rust site preserves an existing environment during installation', function () {
    SSH::fake('exists');
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    SSH::assertNotExecutedContains('cp --');
    SSH::assertNotExecutedContains('.env.vito-initial');
    expect($this->rustSite->fresh()->env_variables)->toBeNull();
});

test('native environment publication can retry without treating a staged file as initialized', function () {
    $ssh = Mockery::mock(SSHFake::class, [''])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command, $log = '') => $log === 'publish-native-env')->once()->andThrow(new SSHCommandError('connection interrupted'));
    SSH::swap($ssh);
    expect(fn () => app(PrepareLaravelRustSite::class)->handle($this->rustSite))->toThrow(SSHCommandError::class);
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeFalse();
    $staged = SSH::getUploadedContent();
    expect($staged)->toContain('APP_ENV=production')->toContain('APP_DEBUG=false')->toContain('APP_KEY=base64:');
    SSH::fake('');
    app(PrepareLaravelRustSite::class)->handle($this->rustSite->fresh());
    SSH::assertExecutedContains('mv --no-clobber');
    expect($this->rustSite->fresh()->env_variables)->toContain('APP_KEY');
});

test('native environment templates use bounded isolated reads and never publish on read failure', function (bool $oversized) {
    $ssh = Mockery::mock(SSHFake::class, [''])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.laravel-rust.has-env')
        ->andReturnUsing(fn ($command): string => str_ends_with($command->getData()['path'], '.env.example') ? 'exists' : '');
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.laravel-rust.read-example')
        ->once()->andReturnUsing(function ($command) use ($ssh, $oversized): string {
            expect((new ReflectionProperty(SSHHelper::class, 'asUser'))->getValue($ssh))->toBe($this->rustSite->user);
            expect($command->render())->toContain('head -c 1048577 --')->not->toContain('sudo');
            if ($oversized === false) {
                throw new SSHCommandError('Permission denied');
            }

            return str_repeat('x', OS::READ_LIMIT + 1);
        });
    SSH::swap($ssh);
    expect(fn () => app(PrepareLaravelRustSite::class)->handle($this->rustSite))->toThrow(SSHCommandError::class);
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeFalse()->and(SSH::getUploadedContent())->toBe('');
    SSH::assertNotExecutedContains('mv --no-clobber');
    SSH::assertNotExecutedContains('.env.vito-initial');
})->with([false, true]);

test('native environment initialization rejects unsupported template values before publication', function () {
    $ssh = Mockery::mock(SSHFake::class, [''])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.laravel-rust.has-env')
        ->andReturnUsing(fn ($command): string => str_ends_with($command->getData()['path'], '.env.example') ? 'exists' : '');
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.laravel-rust.read-example')
        ->once()->andReturn("CUSTOM=\"first line\nsecond line\"\n");
    SSH::swap($ssh);
    expect(fn () => app(PrepareLaravelRustSite::class)->handle($this->rustSite))->toThrow(SSHCommandError::class, 'unsupported values');
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeFalse()->and(SSH::getUploadedContent())->toBe('');
    SSH::assertNotExecutedContains('mv --no-clobber');
    SSH::assertNotExecutedContains('.env.vito-initial');
});

test('native connection urls stay masked for imported and later populated environments', function (bool $imported) {
    SSH::fake($imported ? 'exists' : '');
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $content = "DATABASE_URL=postgres://native:private@localhost/app\nREDIS_URL=redis://:private@localhost\nAPP_URL=https://rust.test";
    SSH::fake($content);
    foreach ([false, true] as $edited) {
        if ($edited) {
            app(UpdateEnv::class)->update($this->rustSite, ['env' => $content]);
        }
        $variables = collect(app(GetEnv::class)->get($this->rustSite, reveal: false)['variables'])->keyBy('key');
        foreach (['DATABASE_URL', 'REDIS_URL'] as $key) {
            expect($variables[$key])->toMatchArray(['is_secret' => true, 'value' => '']);
        }
        expect($variables['APP_URL']['value'])->toBe('https://rust.test');
    }
})->with([false, true]);

test('deployment activation persists an a b a sequence using stale model instances', function () {
    $first = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'active' => false]);
    $second = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'active' => false]);
    $other = Deployment::factory()->create(['site_id' => $this->site->id, 'active' => true]);
    $first->activate();
    $second->activate();
    $first->activate();
    expect($first->fresh()->active)->toBeTrue()->and($second->fresh()->active)->toBeFalse()->and($other->fresh()->active)->toBeTrue();
    expect($this->rustSite->deployments()->where('active', true)->count())->toBe(1);
});

test('laravel rust can retry interrupted initial release preparation without moving its repository', function () {
    $ssh = Mockery::mock(SSHFake::class, ['exists'])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command, $log = '') => $log === 'prepare-native-release')->once()->andThrow(new SSHCommandError('rsync interrupted'));
    SSH::swap($ssh);
    expect(fn () => app(PrepareLaravelRustSite::class)->handle($this->rustSite))->toThrow(SSHCommandError::class);
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeFalse();
    SSH::fake('exists');
    app(PrepareLaravelRustSite::class)->handle($this->rustSite->fresh());
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeTrue();
    SSH::assertExecutedContains("'/home/rustapp/rust.test/source/'");
    SSH::assertNotExecutedContains('mv ');
    SSH::assertNotExecutedContains('cp --');
});

test('native site installation clones directly into its persistent source directory without php', function () {
    $this->rustSite->update(['repository' => 'https://github.com/laravel/cloud-starter-laravel-rust.git', 'php_version' => null]);
    $ssh = Mockery::mock(SSHFake::class, [''])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => str_contains((string) $command, '/source/.git'))->once()->andThrow(new SSHCommandError('not cloned'));
    SSH::swap($ssh);
    $this->mock(Git::class)->shouldReceive('clone')->once()->withArgs(fn (Site $site, string $path): bool => $site->id === $this->rustSite->id && $path === '/home/rustapp/rust.test/source');
    $this->rustSite->type()->install();
    expect($this->rustSite->fresh()->modernDeploymentEnabled())->toBeTrue();
    SSH::assertNotExecutedContains('php-fpm');
});

test('laravel rust site refuses classic deployment and incompatible installed tooling', function () {
    $type = $this->rustSite->type();
    expect(fn () => $type->assertReadyToDeploy())->toThrow(ValidationException::class);
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    SiteToolingState::completeInstall($this->rustSite, 'rust', '1.98');
    expect(fn () => $type->assertReadyToDeploy())->toThrow(ValidationException::class);
    SiteToolingState::completeInstall($this->rustSite, 'rust', '1.99');
    SiteToolingState::completeInstall($this->rustSite, 'node', '23');
    expect(fn () => $type->assertReadyToDeploy())->toThrow(ValidationException::class);
    SiteToolingState::completeInstall($this->rustSite, 'node', '24');
    $type->assertReadyToDeploy();
    expect($type->defaultDeploymentScript())->toContain('exit 1');
});

test('laravel rust site process ports override user environment and follow port changes', function () {
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'environment' => [['key' => 'SERVER_PORT', 'value' => '9999', 'is_secret' => false]]]);
    expect($worker->effectiveEnvironment())->toMatchArray(['SERVER_HOST' => '127.0.0.1', 'SERVER_PORT' => '8500']);
    $this->rustSite->update(['port' => 8501]);
    expect($worker->fresh()->effectiveEnvironment()['SERVER_PORT'])->toBe('8501');
    (new ManageJob($worker->fresh(), 'restart', WorkerStatus::RUNNING))->handle();
    expect(SSH::getUploadedContent())->toContain('SERVER_PORT="8501"');
});

test('laravel rust site rollback restarts the restored binary and propagates start failure', function (bool $fails) {
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'name' => 'app', 'command' => 'env ./.vito/bin/app', 'status' => WorkerStatus::RUNNING]);
    $current = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'second', 'active' => true]);
    $previous = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'first', 'active' => false]);
    SSH::fake($worker->id.':'.$worker->id.'_00: '.($fails ? 'ERROR (spawn error)' : 'started'));
    $job = (new RollbackJob($previous))->withFakeQueueInteractions();
    $job->handle();
    if ($fails) {
        $job->assertFailedWith(RuntimeException::class);
    } else {
        $job->assertNotFailed();
        expect($worker->fresh()->status)->toBe(WorkerStatus::RUNNING);
    }
    expect($previous->fresh()->active)->toBeTrue()->and($current->fresh()->active)->toBeFalse();
    SSH::assertExecutedContains('supervisorctl restart');
})->with([false, true]);

test('laravel rust failed deployment recovery verifies restarted workers', function (bool $fails) {
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'name' => 'app', 'command' => 'env ./.vito/bin/app', 'status' => WorkerStatus::FAILED]);
    $current = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'first', 'active' => true]);
    $failed = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'second', 'active' => false]);
    SSH::fake($worker->id.':'.$worker->id.'_00: '.($fails ? 'ERROR (spawn error)' : 'started'));
    $job = new DeployJob($failed);
    if ($fails) {
        expect(fn () => $job->failed(new RuntimeException('activation failed')))->toThrow(RuntimeException::class, 'Site processes failed to start.');
        expect($worker->fresh()->status)->toBe(WorkerStatus::FAILED);
    } else {
        $job->failed(new RuntimeException('activation failed'));
        expect($current->fresh()->active)->toBeTrue()->and($worker->fresh()->status)->toBe(WorkerStatus::RUNNING);
    }
    expect($failed->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($failed->fresh()->active)->toBeFalse()->and($current->fresh()->active)->toBeTrue();
    SSH::assertExecutedContains('supervisorctl restart');
})->with([false, true]);

test('laravel rust failed rollback restores and verifies the previously active release', function (bool $recoveryFails) {
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'name' => 'app', 'command' => 'env ./.vito/bin/app', 'status' => WorkerStatus::RUNNING]);
    $current = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'second', 'active' => true]);
    $previous = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'first', 'active' => false]);
    SSH::fake($worker->id.':'.$worker->id.'_00: ERROR (spawn error)');
    $payload = serialize(new RollbackJob($previous));
    $job = (new RollbackJob($previous))->withFakeQueueInteractions();
    $job->handle();
    $job->assertFailedWith(RuntimeException::class);
    $job = unserialize($payload);
    SSH::fake($worker->id.':'.$worker->id.'_00: '.($recoveryFails ? 'ERROR (spawn error)' : 'started'));
    if ($recoveryFails) {
        expect(fn () => $job->failed(new RuntimeException('rollback failed')))->toThrow(RuntimeException::class, 'Site processes failed to start.');
        expect($worker->fresh()->status)->toBe(WorkerStatus::FAILED);
    } else {
        $job->failed(new RuntimeException('rollback failed'));
        expect($current->fresh()->active)->toBeTrue()->and($worker->fresh()->status)->toBe(WorkerStatus::RUNNING);
    }
    expect($previous->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($previous->fresh()->active)->toBeFalse()->and($current->fresh()->active)->toBeTrue();
})->with([false, true]);

test('failed rollback without a prior release keeps activation aligned with the switched symlink', function () {
    app(PrepareLaravelRustSite::class)->handle($this->rustSite);
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'name' => 'app', 'command' => 'env ./.vito/bin/app', 'status' => WorkerStatus::RUNNING]);
    $target = Deployment::factory()->create(['site_id' => $this->rustSite->id, 'release' => 'first', 'active' => false]);
    $payload = serialize(new RollbackJob($target));
    SSH::fake($worker->id.':'.$worker->id.'_00: ERROR (spawn error)');
    $job = (new RollbackJob($target))->withFakeQueueInteractions();
    $job->handle();
    $job->assertFailedWith(RuntimeException::class);
    unserialize($payload)->failed(new RuntimeException('rollback failed'));
    expect($target->fresh()->active)->toBeTrue()->and($target->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($target->fresh()->previous_deployment_id)->toBeNull();
});

test('laravel rust sites generate native proxy configuration for supported webservers', function (string $webserver) {
    HostedDomain::factory()->for($this->rustSite)->primary()->create(['domain' => 'rust.test']);
    $this->server->webserver()->update(['name' => $webserver]);
    $vhost = $this->rustSite->fresh()->webserver()->generateVhost($this->rustSite);
    expect($vhost)->toContain('rust.test')->toContain('localhost:8500')->not->toContain('fastcgi');
})->with(['nginx', 'caddy']);

test('laravel rust deployment retries a failed bootstrap process without creating another worker', function () {
    SSH::fake('1:1_00: started');
    $this->rustSite->load('workers');
    $deployment = Deployment::factory()->create(['site_id' => $this->rustSite->id]);
    $this->rustSite->type()->afterDeploy($deployment);
    $worker = $this->rustSite->workers()->sole();
    expect($worker->status)->toBe(WorkerStatus::RUNNING)
        ->and($worker->command)->toBe('env ./.vito/bin/app')
        ->and($worker->user)->toBe('rustapp');
    expect(SSH::getUploadedContent())->toContain('command=env ./.vito/bin/app');
    $worker->update(['status' => WorkerStatus::FAILED]);
    $this->rustSite->fresh()->type()->afterDeploy($deployment);
    expect($this->rustSite->workers()->sole()->id)->toBe($worker->id)
        ->and($worker->fresh()->status)->toBe(WorkerStatus::RUNNING);
    expect(SSH::getUploadedContent())->toContain('command=env ./.vito/bin/app');
    SSH::assertExecutedContains('supervisorctl restart');
});

test('laravel rust activation verifies a new process during deployment and restoration', function (bool $restore) {
    $ssh = Mockery::mock(SSHFake::class, [''])->makePartial();
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.services.process-manager.supervisor.create-worker')
        ->once()->andReturn('1:1_00: ERROR (already started)');
    $ssh->shouldReceive('exec')->withArgs(fn ($command) => $command instanceof View && $command->name() === 'ssh.services.process-manager.supervisor.restart-workers')
        ->once()->andReturn('1:1_00: ERROR (spawn error)');
    SSH::swap($ssh);
    $this->rustSite->load('workers');
    $deployment = Deployment::factory()->create(['site_id' => $this->rustSite->id]);
    $hook = $restore ? 'afterReleaseRestore' : 'afterDeploy';
    expect(fn () => $this->rustSite->type()->{$hook}($deployment))->toThrow(RuntimeException::class, 'Site processes failed to start.');
    expect($this->rustSite->workers()->sole()->status)->toBe(WorkerStatus::FAILED);
})->with([false, true]);

test('laravel rust first process failure is persisted and bubbles up to deployment', function () {
    $this->mock(InstallWorker::class)->shouldReceive('install')->once()->andThrow(new RuntimeException('Process failed to start'));
    $deployment = Deployment::factory()->create(['site_id' => $this->rustSite->id]);
    expect(fn () => $this->rustSite->type()->afterDeploy($deployment))->toThrow(RuntimeException::class, 'Process failed to start');
    $this->assertDatabaseHas('workers', ['site_id' => $this->rustSite->id, 'status' => WorkerStatus::FAILED->value]);
    Event::assertDispatched(SocketEvent::class, fn ($event) => $event->data->type === 'worker.updated');
    $this->mock(InstallWorker::class)->shouldReceive('install')->once()->withArgs(fn (Worker $worker): bool => $worker->site_id === $this->rustSite->id)
        ->andThrow(new RuntimeException('Process retry failed'));
    expect(fn () => $this->rustSite->fresh()->type()->afterDeploy($deployment))->toThrow(RuntimeException::class, 'Process retry failed');
    expect($this->rustSite->workers()->sole()->status)->toBe(WorkerStatus::FAILED);
});

test('laravel rust uses each component allocated port even with an environment wide port', function () {
    $application = Application::factory()->create(['runtime' => 'laravel-rust']);
    foreach ([8500, 8501] as $port) {
        $environment = Environment::factory()->for($application)->create(['runtime_version' => '1.99']);
        EnvironmentVariable::factory()->for($environment)->create(['key' => 'SERVER_PORT', 'value' => '9000']);
        $component = Component::factory()->for($environment)->for($this->server)->create(['user' => 'app'.$port]);
        ComponentCapability::factory()->for($component)->create(['capability' => 'web', 'config' => ['port' => $port]]);
        expect(ComponentVariables::resolve($component)['PORT']['value'])->toBe((string) $port);
    }
    expect((new LaravelRust)->startCommand())->toBe('env SERVER_HOST=127.0.0.1 SERVER_PORT="$PORT" ./.vito/bin/app');
});
