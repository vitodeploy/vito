<?php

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
