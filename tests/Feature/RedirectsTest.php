<?php

use App\Enums\RedirectStatus;
use App\Facades\SSH;
use App\Models\Redirect;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('see redirects', function () {
    $this->actingAs($this->user);

    Redirect::factory()->create([
        'site_id' => $this->site->id,
    ]);

    $this->get(route('redirects', [
        'server' => $this->server,
        'site' => $this->site,
    ]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('redirects/index'));
});

test('delete redirect', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $redirect = Redirect::factory()->create([
        'site_id' => $this->site->id,
    ]);

    $this->delete(route('redirects.destroy', [
        'server' => $this->server,
        'site' => $this->site,
        'redirect' => $redirect,
    ]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('redirects', [
        'id' => $redirect->id,
    ]);
});

test('create redirect', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('redirects.store', [
        'server' => $this->server,
        'site' => $this->site,
    ]), [
        'from' => 'some-path',
        'to' => 'https://example.com/redirect',
        'mode' => 301,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'from' => 'some-path',
        'to' => 'https://example.com/redirect',
        'mode' => 301,
        'status' => RedirectStatus::READY,
    ]);
});

test('create proxy redirect with websocket', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('redirects.store', [
        'server' => $this->server,
        'site' => $this->site,
    ]), [
        'from' => '/app',
        'to' => 'https://backend.example.com',
        'mode' => 1000,
        'websocket' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'from' => '/app',
        'to' => 'https://backend.example.com',
        'mode' => 1000,
        'websocket' => true,
        'status' => RedirectStatus::READY,
    ]);
});

test('websocket forced off when not proxy mode', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('redirects.store', [
        'server' => $this->server,
        'site' => $this->site,
    ]), [
        'from' => '/app',
        'to' => 'https://example.com/redirect',
        'mode' => 301,
        'websocket' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'from' => '/app',
        'mode' => 301,
        'websocket' => false,
    ]);
});

test('update redirect', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $redirect = Redirect::factory()->create([
        'site_id' => $this->site->id,
        'mode' => 301,
    ]);

    $this->put(route('redirects.update', [
        'server' => $this->server,
        'site' => $this->site,
        'redirect' => $redirect,
    ]), [
        'from' => 'updated-path',
        'to' => 'https://example.com/updated',
        'mode' => 302,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'id' => $redirect->id,
        'from' => 'updated-path',
        'to' => 'https://example.com/updated',
        'mode' => 302,
        'status' => RedirectStatus::READY,
    ]);
});

test('update redirect to proxy with websocket', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $redirect = Redirect::factory()->create([
        'site_id' => $this->site->id,
        'mode' => 301,
        'websocket' => false,
    ]);

    $this->put(route('redirects.update', [
        'server' => $this->server,
        'site' => $this->site,
        'redirect' => $redirect,
    ]), [
        'from' => 'ws-path',
        'to' => 'https://backend.example.com',
        'mode' => 1000,
        'websocket' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'id' => $redirect->id,
        'mode' => 1000,
        'websocket' => true,
    ]);
});

test('update redirect away from proxy forces websocket off', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $redirect = Redirect::factory()->create([
        'site_id' => $this->site->id,
        'mode' => 1000,
        'websocket' => true,
    ]);

    $this->put(route('redirects.update', [
        'server' => $this->server,
        'site' => $this->site,
        'redirect' => $redirect,
    ]), [
        'from' => 'plain-path',
        'to' => 'https://example.com/plain',
        'mode' => 301,
        'websocket' => true,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', [
        'id' => $redirect->id,
        'mode' => 301,
        'websocket' => false,
    ]);
});

test('redirect listing rejects a site from another server', function () {
    $otherServer = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->server->project_id,
    ]);
    $service = $this->server->webserver()->replicate();
    $service->server_id = $otherServer->id;
    $service->save();
    $site = Site::factory()->create(['server_id' => $otherServer->id]);
    $redirect = Redirect::factory()->create(['site_id' => $site->id]);

    $this->actingAs($this->user)->get(route('redirects', [
        'server' => $this->server,
        'site' => $site,
    ]))->assertForbidden();

    $this->assertDatabaseHas('redirects', ['id' => $redirect->id, 'site_id' => $site->id]);
});

test('redirects reject values that could inject webserver config', function (string $field, string $value) {
    SSH::fake();
    $this->actingAs($this->user);

    $input = array_replace(['from' => '/safe', 'to' => 'https://example.com/new', 'mode' => 301], [$field => $value]);
    $redirect = Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/existing', 'mode' => 301]);

    $this->post(route('redirects.store', ['server' => $this->server, 'site' => $this->site]), $input)
        ->assertSessionHasErrors($field);
    $this->put(route('redirects.update', ['server' => $this->server, 'site' => $this->site, 'redirect' => $redirect]), $input)
        ->assertSessionHasErrors($field);

    $this->assertDatabaseMissing('redirects', ['from' => $input['from']]);
    $this->assertDatabaseHas('redirects', ['id' => $redirect->id, 'from' => '/existing']);
})->with([
    'from newline' => ['from', "/x\nInclude /etc/passwd"],
    'from tab' => ['from', "/a\tb"],
    'from space' => ['from', '/private /public'],
    'from space after regex' => ['from', '~ ^/a /b'],
    'from backtick' => ['from', '/a`id`'],
    'from quote' => ['from', '/a"b'],
    'from brace' => ['from', '/a{b'],
    'from semicolon' => ['from', '/a;b'],
    'to quote' => ['to', 'https://example.com/a"b'],
    'to brace' => ['to', 'https://example.com/{a}'],
]);

test('legacy redirects can still be edited without changing their path', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $redirect = Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/legacy?page',
        'to' => "https://example.com/it's",
        'mode' => 301,
    ]);

    $this->put(route('redirects.update', [
        'server' => $this->server,
        'site' => $this->site,
        'redirect' => $redirect,
    ]), ['from' => '/legacy?page', 'to' => "https://example.com/it's", 'mode' => 302])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', ['id' => $redirect->id, 'mode' => 302]);
});

test('documented nginx proxy expressions are accepted', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('redirects.store', ['server' => $this->server, 'site' => $this->site]), [
        'from' => '~ ^/app(s)?/',
        'to' => 'http://0.0.0.0:8089',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => true,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('redirects', ['site_id' => $this->site->id, 'from' => '~ ^/app(s)?/']);
});

test('nginx location modifiers stay accepted', function (string $from) {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('redirects.store', ['server' => $this->server, 'site' => $this->site]), [
        'from' => $from,
        'to' => 'http://127.0.0.1:9000',
        'mode' => Redirect::MODE_PROXY,
    ])->assertSessionDoesntHaveErrors();
})->with(['= /health', '^~ /static', '~* ^/legacy']);

test('location modifiers are only accepted for proxy redirects', function (string $from) {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('redirects.store', ['server' => $this->server, 'site' => $this->site]), [
        'from' => $from,
        'to' => 'https://example.com/new',
        'mode' => 301,
    ])->assertSessionHasErrors('from');
})->with(['= /old', '^~ /old', '~ ^/old']);
