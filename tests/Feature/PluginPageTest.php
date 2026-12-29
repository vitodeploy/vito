<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Plugins\PluginPage;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->viewPath = storage_path('framework/testing/plugin-page-'.getmypid());
    File::ensureDirectoryExists($this->viewPath);
    View::addNamespace('sample', $this->viewPath);
    vitoPestFeaturePluginPageTestWriteView('<p>Hello {{ $name ?? "nobody" }}</p>');

    Route::middleware(['web', 'auth', 'has-project'])->group(function () {
        Route::name('sample.index')->get('/sample', fn () => PluginPage::make(test()->view, ['name' => 'Vito'])->title('Sample'));
        Route::name('sample.server')->get('/servers/{server}/sample', fn (Server $server) => PluginPage::make(test()->view));
        Route::name('sample.site')->get('/servers/{server}/sites/{site}/sample', fn (Server $server, Site $site) => PluginPage::make(test()->view));
        Route::name('sample.untyped')->get('/servers/{server}/sample-untyped', fn () => PluginPage::make(test()->view));
        Route::name('sample.store')->post('/sample', function (Request $request) {
            $request->validate(['email' => 'required'], ['email.required' => 'An email is needed']);

            return back()->with('success', 'Sample saved');
        });
    });
});

afterEach(function () {
    File::deleteDirectory($this->viewPath);
});

function vitoPestFeaturePluginPageTestWriteView(string $contents): void
{
    $name = md5($contents);
    File::put(test()->viewPath."/{$name}.blade.php", $contents);
    test()->view = "sample::{$name}";
}

function vitoPestFeaturePluginPageTestHtml(): string
{
    return test()->get(route('sample.index'))->assertSuccessful()->inertiaProps('html');
}

test('a main page renders the view without a server', function () {
    $this->actingAs($this->user);

    $this->get(route('sample.index'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('plugins/page')
            ->where('title', 'Sample')
            ->where('html', fn (string $html) => str_ends_with($html, '<p>Hello Vito</p>'))
            ->missing('server')
            ->missing('site'));
});

test('a server page shares the server', function () {
    $this->actingAs($this->user);

    $this->get(route('sample.server', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('plugins/page')
            ->where('title', 'Plugin')
            ->where('server.id', $this->server->id)
            ->missing('site'));
});

test('a site page shares the server and the site', function () {
    $this->actingAs($this->user);

    $this->get(route('sample.site', [$this->server, $this->site]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('plugins/page')
            ->where('server.id', $this->server->id)
            ->where('site.id', $this->site->id));
});

test('the head block comes before a fragment', function () {
    $this->actingAs($this->user);
    vitoPestFeaturePluginPageTestWriteView('<header>Top</header>');

    expect(vitoPestFeaturePluginPageTestHtml())
        ->toStartWith('<base target="_top">')
        ->toEndWith('</script><header>Top</header>');
});

test('the head block goes inside the head of a full document', function (string $start) {
    $this->actingAs($this->user);
    vitoPestFeaturePluginPageTestWriteView("{$start}<title>Sample</title><body class=\"page\"><header>Top</header></body></html>");

    $html = vitoPestFeaturePluginPageTestHtml();
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($html)->toStartWith($start.'<base target="_top">');
    expect($document->doctype?->name)->toBe('html');
    expect($document->documentElement->className)->toBe('app');
    expect($document->querySelectorAll('head > base[target="_top"]')->length)->toBe(1);
    expect($document->querySelectorAll('head > script')->length)->toBe(1);
    expect($document->querySelector('head > title')->textContent)->toBe('Sample');
    expect($document->body->className)->toBe('page');
})->with([
    'plain head' => '<!doctype html><html class="app"><head>',
    'upper case' => '<!DOCTYPE HTML><HTML class="app"><HEAD>',
    'head attributes' => '<!doctype html><html class="app"><head class="a" data-b>',
    'quoted angle bracket' => '<!doctype html><html class="app"><head data-note="a > b">',
    'head in a comment' => "<!doctype html>\n<!-- <head> placeholder -->\n<html class=\"app\">\n<head>",
    'empty comment' => '<!doctype html><!--><html class="app"><!---><head>',
    'comment closed with a bang' => '<!doctype html><!-- note --!><html class="app"><head>',
    'no head tag' => '<!doctype html><html class="app">',
    'quote in an unquoted value' => '<!doctype html><html class="app" data-x=it\'s><head>',
    'byte order mark' => "\u{FEFF}<!doctype html><html class=\"app\"><head>",
]);

test('an xml prolog stays in front of the head block', function () {
    $this->actingAs($this->user);
    $start = '<?xml version="1.0"?><!doctype html><html class="app"><head>';
    vitoPestFeaturePluginPageTestWriteView('{!! base64_decode("'.base64_encode($start).'") !!}<title>Sample</title></head><body></body></html>');

    expect(vitoPestFeaturePluginPageTestHtml())->toStartWith($start.'<base target="_top">');
});

test('the page shows validation errors and flash messages after a form post', function () {
    $this->actingAs($this->user);
    vitoPestFeaturePluginPageTestWriteView('{{ $errors->first("email") }}|{{ session("success") }}');

    $this->from(route('sample.index'))
        ->followingRedirects()
        ->post(route('sample.store'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('html', fn (string $html) => str_ends_with($html, 'An email is needed|')));

    $this->from(route('sample.index'))
        ->followingRedirects()
        ->post(route('sample.store'), ['email' => 'user@example.com'])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('html', fn (string $html) => str_ends_with($html, '|Sample saved')));
});

test('a user without access to the project cannot see server and site pages', function () {
    $user = User::factory()->create();
    $user->ensureHasDefaultProject();
    $this->actingAs($user);

    $this->get(route('sample.server', $this->server))->assertForbidden();
    $this->get(route('sample.site', [$this->server, $this->site]))->assertForbidden();
});

test('a site page is forbidden under another server', function () {
    $this->actingAs($this->user);
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->server->project_id,
    ]);

    $this->get(route('sample.site', [$server, $this->site]))->assertForbidden();
});

test('a server page is forbidden when the route does not type-hint the server', function () {
    $this->actingAs($this->user);

    $this->get(route('sample.untyped', $this->server))->assertForbidden();
});

test('invalid utf-8 in the view is replaced', function () {
    $this->actingAs($this->user);
    vitoPestFeaturePluginPageTestWriteView("<p>a\xFFb</p>");

    expect(vitoPestFeaturePluginPageTestHtml())->toEndWith('<p>a?b</p>');
});

test('switching site from an unnamed page falls back to the application page', function () {
    $this->actingAs($this->user);
    Route::middleware(['web', 'auth'])->get('/servers/{server}/sites/{site}/unnamed', fn (Server $server, Site $site) => PluginPage::make(test()->view));
    $site = Site::factory()->create(['server_id' => $this->server->id]);

    $this->from("/servers/{$this->server->id}/sites/{$this->site->id}/unnamed")
        ->post(route('sites.switch', [$this->server, $site]))
        ->assertRedirect(route('application', [$this->server, $site]));
});

test('switching project from an unnamed page falls back to the servers page', function () {
    $this->actingAs($this->user);
    Route::middleware(['web', 'auth'])->get('/unnamed', fn () => PluginPage::make(test()->view));

    $this->from('/unnamed')
        ->patch(route('projects.switch', $this->user->currentProject))
        ->assertRedirect(route('servers'));
});

test('switching site stays on the plugin page', function () {
    $this->actingAs($this->user);
    $site = Site::factory()->create(['server_id' => $this->server->id]);

    $this->from(route('sample.site', [$this->server, $this->site]))
        ->post(route('sites.switch', [$this->server, $site]))
        ->assertRedirect(route('sample.site', [$this->server, $site]));
});

test('switching site from a page with another parameter falls back to the application page', function () {
    $this->actingAs($this->user);
    Route::middleware(['web', 'auth'])->get('/my-plugin/{site}/{tab}', fn (Site $site, string $tab) => PluginPage::make(test()->view))->name('sample.tab');
    Route::getRoutes()->refreshNameLookups();
    $site = Site::factory()->create(['server_id' => $this->server->id]);

    $this->from("/my-plugin/{$this->site->id}/logs")
        ->post(route('sites.switch', [$this->server, $site]))
        ->assertRedirect(route('application', [$this->server, $site]));
});

test('switching from a page that answers a post request falls back', function () {
    $this->actingAs($this->user);
    Route::middleware(['web', 'auth'])->post('/servers/{server}/sites/{site}/preview', fn (Server $server, Site $site) => PluginPage::make(test()->view));
    $site = Site::factory()->create(['server_id' => $this->server->id]);
    $this->from("/servers/{$this->server->id}/sites/{$this->site->id}/preview");

    $this->post(route('sites.switch', [$this->server, $site]))
        ->assertRedirect(route('application', [$this->server, $site]));
    $this->patch(route('projects.switch', $this->user->currentProject))
        ->assertRedirect(route('servers'));
});
