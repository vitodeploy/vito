<?php

use App\Facades\SSH;
use App\Services\Webserver\Apache;
use App\Services\Webserver\Caddy;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('default template matches nginx webserver', function () {
    $this->actingAs($this->user);

    $this->get(route('site-settings.vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]))
        ->assertOk()
        ->assertJson(fn ($json) => $json->where('template', fn (string $t) => str_contains($t, 'server {') && str_contains($t, 'fastcgi_pass')));
});

test('default template matches apache webserver', function () {
    $this->server->webserver()?->update(['name' => Apache::id()]);

    $this->actingAs($this->user);

    $this->get(route('site-settings.vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]))
        ->assertOk()
        ->assertJson(fn ($json) => $json->where('template', fn (string $t) => str_contains($t, '<VirtualHost') && str_contains($t, 'SetHandler')));
});

test('default template matches caddy webserver', function () {
    $this->server->webserver()?->update(['name' => Caddy::id()]);

    $this->actingAs($this->user);

    $this->get(route('site-settings.vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]))
        ->assertOk()
        ->assertJson(fn ($json) => $json->where('template', fn (string $t) => str_contains($t, 'php_fastcgi') || str_contains($t, 'reverse_proxy') || str_contains($t, 'root *')));
});

test('a template the webserver rejects is not saved', function () {
    $this->server->webserver()->update(['name' => 'apache']);
    $this->site->update(['vhost_template' => 'previous {{primary_domain}}']);
    SSH::fake();
    SSH::execWillFail('apachectl configtest');
    $this->actingAs($this->user);

    $this->put(route('site-settings.update-vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), ['template' => 'broken {{primary_domain}}'])->assertSessionHasErrors('template');

    expect($this->site->refresh()->vhost_template)->toBe('previous {{primary_domain}}');
});

test('a template that cannot be rendered is not saved', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->put(route('site-settings.update-vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), ['template' => '{{#is_php}} unclosed'])->assertSessionHasErrors('template');

    expect($this->site->refresh()->vhost_template)->toBeNull();
    SSH::assertNotExecutedContains('sites-available');
});

test('a template nginx rejects restores the previous vhost on the server', function () {
    $this->site->update(['vhost_template' => 'previous {{primary_domain}}']);
    SSH::fake();
    SSH::execWillFail('systemctl reload nginx');
    $this->actingAs($this->user);

    $this->put(route('site-settings.update-vhost-template', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), ['template' => 'broken {{primary_domain}}'])->assertSessionHasErrors('template');

    expect($this->site->refresh()->vhost_template)->toBe('previous {{primary_domain}}');
    expect(SSH::getUploadedContent())->toContain('previous '.$this->site->domain);
});
