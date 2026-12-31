<?php

use App\Models\Site;
use App\Models\Worker;
use App\SiteTypes\LaravelRust;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->rustSite = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'testuser',
        'path' => '/home/testuser/example.com',
        'port' => 8080,
        'type' => LaravelRust::id(),
        'type_data' => [],
    ]);
    $this->siteType = new LaravelRust($this->rustSite);
});

test('identity and requirements', function () {
    expect(LaravelRust::id())->toBe('laravel-rust')
        ->and($this->siteType->language())->toBe('rust')
        ->and($this->siteType->requiredServices())->toBe(['webserver', 'process_manager'])
        ->and(LaravelRust::createTimeTools())->toBe(['rust', 'node'])
        ->and(LaravelRust::requiredTooling())->toBe(['rust', 'node'])
        ->and(config('site.types.laravel-rust.label'))->toBe('Laravel Rust')
        ->and(LaravelRust::formFields()[0]->toArray()['componentProps'])->toBe(['versions' => ['1.101', '1.100', '1.99']]);
});

test('default deployment script builds the binary and assets then migrates', function () {
    expect($this->siteType->defaultDeploymentScript())->toBe(implode("\n\n", [
        'git pull origin $BRANCH',
        trim(File::get(resource_path('deployment-scripts/presets/laravel-rust/build.sh'))),
        <<<'BASH'
        grep -Eq "^[[:space:]]*(export[[:space:]]+)?APP_KEY[[:space:]]*=[[:space:]]*(\"[^\"]|'[^']|[^\"'#[:space:]])" .env || ./target/release/app key:generate
        BASH,
        './target/release/app migrate --force',
    ])."\n");
});

test('start command binds the release binary to localhost and the site port', function () {
    $reflection = new ReflectionMethod($this->siteType, 'startCommand');

    expect($reflection->invoke($this->siteType))->toBe('env SERVER_HOST=127.0.0.1 SERVER_PORT=8080 ./target/release/app');

    $this->rustSite->update(['type_data' => ['start_command' => './target/release/app --custom']]);

    expect($reflection->invoke(new LaravelRust($this->rustSite->refresh())))->toBe('./target/release/app --custom');
});

test('a recreated app worker with the default command is adopted', function () {
    $worker = Worker::factory()->create(['server_id' => $this->server->id, 'site_id' => $this->rustSite->id, 'name' => 'app', 'command' => $this->siteType->suggestedStartCommand()]);
    $this->rustSite->update(['type_data' => ['bootstrap_worker_id' => $worker->id + 1]]);

    expect($this->siteType->bootstrapWorker()?->id)->toBe($worker->id);
});

test('data defaults to the newest toolchains and the site port', function () {
    expect($this->siteType->data([]))->toBe([
        'rust_version' => '1.101',
        'node_version' => '26',
        'start_command' => 'env SERVER_HOST=127.0.0.1 SERVER_PORT=8080 ./target/release/app',
    ])->and($this->siteType->data(['rust_version' => '1.99', 'node_version' => '22', 'start_command' => './app']))->toBe([
        'rust_version' => '1.99',
        'node_version' => '22',
        'start_command' => './app',
    ]);
});

test('create rules require supported toolchain versions', function (array $input, bool $passes) {
    $rules = array_intersect_key($this->siteType->createRules($input), array_flip(['rust_version', 'node_version', 'port']));

    $validator = validator($input, $rules);
    expect($validator->passes())->toBe($passes);
    if (isset($input['rust_version']) && $validator->errors()->has('rust_version')) {
        expect($validator->errors()->first('rust_version'))->toContain('Rust 1.99 or later', 'choose another user');
    }
})->with([
    'supported' => [['rust_version' => '1.99', 'node_version' => '24', 'port' => 3000], true],
    'unsupported rust' => [['rust_version' => '1.50', 'node_version' => '24', 'port' => 3000], false],
    'rust older than the framework needs' => [['rust_version' => '1.98', 'node_version' => '24', 'port' => 3000], false],
    'missing node' => [['rust_version' => '1.99', 'port' => 3000], false],
    'privileged port' => [['rust_version' => '1.99', 'node_version' => '24', 'port' => 80], false],
]);
