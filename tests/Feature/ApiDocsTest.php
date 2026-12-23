<?php

use App\Models\Site;
use App\SiteTypes\NodeJS;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

test('api docs endpoint returns html documentation', function () {
    $response = $this->get('/api/docs');

    $response->assertSuccessful();
});

test('api yaml endpoint returns valid yaml specification', function () {
    $response = $this->get('/api.yaml');

    $response->assertSuccessful();
    $response->assertHeader('content-type', 'text/yaml; charset=UTF-8');
    $response->assertHeader('cache-control', 'must-revalidate, no-cache, no-store, private');
    $response->assertHeader('pragma', 'no-cache');
    $response->assertHeader('expires', '0');

    $yamlContent = $response->getContent();
    $this->assertStringContainsString('openapi: 3.0.0', $yamlContent);
    $this->assertStringContainsString("title: 'VitoDeploy API'", $yamlContent);
    $this->assertStringContainsString('version: 1.0.0', $yamlContent);
    $this->assertStringContainsString("description: 'Complete API documentation for VitoDeploy - Free and Self-Hosted server management tool'", $yamlContent);
});

test('api docs name every site type that requires a create site field', function (string $field) {
    $spec = Yaml::parseFile(public_path('api-docs/openapi/sites.yaml'));
    $create = collect($spec['paths'])->pluck('post')->filter()->firstWhere('summary', 'Create site');
    $description = $create['requestBody']['content']['application/json']['schema']['properties'][$field]['description'];
    preg_match('/Required for ([^.;]+)/', $description, $required);
    preg_match_all('/`([^`]+)`/', $required[1], $documented);

    $types = collect(array_keys(config('site.types')))
        ->reject(fn (string $type): bool => $type === NodeJS::id())
        ->filter(fn (string $type): bool => in_array('required', (new Site(['server_id' => $this->server->id, 'type' => $type]))->type()->createRules([
            'use_source_control' => true,
            'package_manager' => 'bun',
        ])[$field] ?? [], true));

    expect(collect($documented[1])->intersect(array_keys(config('site.types')))->sort()->values()->all())
        ->toBe($types->sort()->values()->all());
})->with(['repository', 'branch', 'source_control', 'port', 'node_version', 'bun_version', 'rust_version']);
