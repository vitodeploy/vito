<?php

use App\Models\Site;
use App\SiteTypes\LaravelGo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->goSite = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'testuser',
        'path' => '/home/testuser/example.com',
        'port' => 8080,
        'type' => LaravelGo::id(),
        'type_data' => [],
    ]);
    $this->siteType = new LaravelGo($this->goSite);
});

test('identity and requirements', function () {
    expect(LaravelGo::id())->toBe('laravel-go')
        ->and($this->siteType->language())->toBe('go')
        ->and($this->siteType->requiredServices())->toBe(['webserver', 'process_manager'])
        ->and(LaravelGo::createTimeTools())->toBe(['go', 'node'])
        ->and(LaravelGo::requiredTooling())->toBe(['go', 'node'])
        ->and(config('site.types.laravel-go.label'))->toBe('Laravel Go')
        ->and(LaravelGo::formFields()[0]->toArray())->toMatchArray([
            'componentProps' => ['versions' => ['1.27']],
            'description' => 'Laravel Go needs Go 1.27 or later.',
        ]);
});

test('default deployment script builds the assets and binary then migrates', function () {
    expect($this->siteType->defaultDeploymentScript())->toBe(implode("\n\n", [
        'git pull origin $BRANCH',
        trim(File::get(resource_path('deployment-scripts/presets/laravel-go/build.sh'))),
        <<<'BASH'
        grep -Eq "^[[:space:]]*(export[[:space:]]+)?APP_KEY[[:space:]]*=[[:space:]]*(\"[^\"]|'[^']|[^\"'#[:space:]])" .env || ./app key:generate
        BASH,
        './app migrate --force',
    ])."\n");
});

test('start command binds the binary to localhost and the site port', function () {
    expect($this->siteType->suggestedStartCommand())->toBe('env SERVER_HOST=127.0.0.1 SERVER_PORT=8080 ./app');
});

test('data defaults to the newest toolchains and the site port', function () {
    expect($this->siteType->data([]))->toBe([
        'go_version' => '1.27',
        'node_version' => '26',
        'start_command' => 'env SERVER_HOST=127.0.0.1 SERVER_PORT=8080 ./app',
    ]);
});

test('create rules require supported toolchain versions', function (array $input, bool $passes) {
    $rules = array_intersect_key($this->siteType->createRules($input), array_flip(['go_version', 'node_version', 'port']));

    $validator = validator($input, $rules);
    expect($validator->passes())->toBe($passes);
    if (isset($input['go_version']) && $validator->errors()->has('go_version')) {
        expect($validator->errors()->first('go_version'))->toContain('Go 1.27 or later', 'choose another user');
    }
})->with([
    'supported' => [['go_version' => '1.27', 'node_version' => '24', 'port' => 3000], true],
    'go older than the framework needs' => [['go_version' => '1.26', 'node_version' => '24', 'port' => 3000], false],
    'missing node' => [['go_version' => '1.27', 'port' => 3000], false],
]);
