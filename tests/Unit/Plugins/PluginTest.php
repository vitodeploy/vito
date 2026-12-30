<?php

use App\Actions\Bootstrap\GetBootstrap;
use App\Actions\Plugins\BootPlugins;
use App\Actions\Plugins\DisablePlugin;
use App\Actions\Plugins\DiscoverPlugins;
use App\Actions\Plugins\EnablePlugin;
use App\Actions\Plugins\GetPluginInstance;
use App\Actions\Plugins\Github\CheckForUpdates;
use App\Actions\Plugins\Github\DownloadRelease;
use App\Actions\Plugins\Github\GetReleaseInfo;
use App\Actions\Plugins\Github\InstallGithubPlugin;
use App\Actions\Plugins\Github\UpdateGithubPlugin;
use App\Actions\Plugins\InstallPlugin;
use App\Actions\Plugins\PluginCache;
use App\Actions\Plugins\UninstallPlugin;
use App\DTOs\GitHub\AuthorDto;
use App\DTOs\GitHub\ReleaseDto;
use App\Models\Plugin;
use App\Models\PluginError;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterMailProvider;
use App\Plugins\RegisterNavigationItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

class NavigationPlugin extends AbstractPlugin
{
    public function boot(): void
    {
        RegisterNavigationItem::make('working')->register();
    }
}

class FailingNavigationPlugin extends AbstractPlugin
{
    public function boot(): void
    {
        RegisterNavigationItem::make('failing')->register();
        RegisterNavigationItem::make('out-of-range')->order(951)->register();
    }
}

class FailingMailProviderPlugin extends AbstractPlugin
{
    public function boot(): void
    {
        RegisterMailProvider::make('failing')->register();

        throw new RuntimeException('Boot failed');
    }
}

beforeEach(function () {
    $this->repoUrl = 'https://github.com/RichardAnderson/VitoOctanePlugin';
    $this->pluginPath = app_path('Vito/Plugins');
    $this->backupPath = storage_path('plugins_backup_'.time());

    vitoPestUnitPluginsPluginTestMovePlugins($this->pluginPath, $this->backupPath);
    File::makeDirectory($this->pluginPath, 0755, true);

    Plugin::truncate();
    PluginError::truncate();

    app(GetPluginInstance::class)->clear();

    $this->bootstrapPath = sys_get_temp_dir().'/vito-plugin-routes-'.uniqid();
    app()->useBootstrapPath($this->bootstrapPath);
    vitoPestUnitPluginsPluginTestCacheRoutes();
});

afterEach(function () {
    vitoPestUnitPluginsPluginTestMovePlugins($this->backupPath, $this->pluginPath);
    File::deleteDirectory($this->bootstrapPath);
});

function vitoPestUnitPluginsPluginTestCacheRoutes(): string
{
    $path = app()->getCachedRoutesPath();
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php');

    return $path;
}

function vitoPestUnitPluginsPluginTestInstallExamplePlugin(): Plugin
{
    $fromFile = implode(
        DIRECTORY_SEPARATOR,
        [__DIR__, 'Example', 'Repo', 'Plugin.php'],
    );

    $toFile = implode(
        DIRECTORY_SEPARATOR,
        [test()->pluginPath, 'Example', 'Repo', 'Plugin.php']
    );

    File::ensureDirectoryExists(dirname($toFile));
    if (! File::copy($fromFile, $toFile)) {
        test()->fail("Failed to copy example plugin from '$fromFile' to '$toFile'");
    }

    $folder = implode(DIRECTORY_SEPARATOR, ['Example', 'Repo']);

    $discovery = app(DiscoverPlugins::class);
    $discovery->handle();

    return Plugin::where('folder', $folder)->first();
}

function vitoPestUnitPluginsPluginTestMovePlugins(string $from, string $to): void
{
    File::deleteDirectory($to);
    File::makeDirectory(path: $to, recursive: true, force: true);
    File::moveDirectory($from, $to, true);
}

function vitoPestUnitPluginsPluginTestCreateTestReleaseDto(string $tagName = '1.0.2', string $repoName = 'repo'): ReleaseDto
{
    return new ReleaseDto(
        url: "https://api.github.com/repos/username/{$repoName}/releases/123456",
        tagName: $tagName,
        name: "Release {$tagName}",
        draft: false,
        preRelease: false,
        createdAt: Carbon::now(),
        updatedAt: Carbon::now(),
        publishedAt: Carbon::now(),
        author: new AuthorDto('username', 'https://api.github.com/username', 'individual'),
        tarUrl: "https://api.github.com/repos/username/{$repoName}/tarball/{$tagName}",
        zipUrl: "https://github.com/username/{$repoName}/archive/{$tagName}.zip",
        body: "Release notes for version {$tagName}"
    );
}

function vitoPestUnitPluginsPluginTestInstallDemoPlugin(): Plugin
{
    $zip = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Artifacts', 'VitoOctanePlugin-1.0.2.zip']);

    app()->bind(DownloadRelease::class, function () use ($zip) {
        $mock = Mockery::mock(DownloadRelease::class);
        $mock->shouldReceive('handle')
            ->andReturnUsing(function ($release, $location) use ($zip) {
                File::ensureDirectoryExists(dirname($location));
                if (! File::copy($zip, $location)) {
                    throw new Exception("Unable to copy file from $zip to $location");
                }
            });

        return $mock;
    });

    app()->bind(GetReleaseInfo::class, function () {
        $mock = Mockery::mock(GetReleaseInfo::class);
        $mock->shouldReceive('handle')
            ->andReturn(vitoPestUnitPluginsPluginTestCreateTestReleaseDto());

        return $mock;
    });

    $action = app(InstallGithubPlugin::class);

    return $action->handle(test()->repoUrl);
}

function vitoPestUnitPluginsPluginTestGetPluginPath(Plugin $plugin): string
{
    return implode(DIRECTORY_SEPARATOR, [test()->pluginPath, $plugin->folder]);
}

function vitoPestUnitPluginsPluginTestCreateFakePlugin(): Plugin
{
    $folder = implode(DIRECTORY_SEPARATOR, ['ExampleUser', 'ExampleRepo']);
    $path = implode(DIRECTORY_SEPARATOR, [test()->pluginPath, $folder]);
    File::makeDirectory($path, 0755, true);

    $discovery = app(DiscoverPlugins::class);
    $discovery->handle();

    return Plugin::where('folder', $folder)->first();
}

function vitoPestUnitPluginsPluginTestCreateEnabledPlugin(string $class): Plugin
{
    return Plugin::query()->create([
        'folder' => $class,
        'namespace' => $class,
        'is_installed' => true,
        'is_enabled' => true,
    ]);
}

test('can install plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();
    $path = vitoPestUnitPluginsPluginTestGetPluginPath($plugin);

    expect(File::isDirectory($path))->toMatchConstraint($this->isTrue());
    expect(File::isEmptyDirectory($path))->toMatchConstraint($this->isFalse());
    expect($plugin->is_installed)->toMatchConstraint($this->isTrue());
});

test('can enable plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();

    $routes = vitoPestUnitPluginsPluginTestCacheRoutes();

    $action = app(EnablePlugin::class);
    $action->handle($plugin);

    $plugin->refresh();
    expect($plugin->is_enabled)->toMatchConstraint($this->isTrue());
    expect($routes)->not->toBeFile();
});

test('can disable plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();

    $plugin->is_enabled = true;
    $plugin->save();

    $routes = vitoPestUnitPluginsPluginTestCacheRoutes();

    $disable = app(DisablePlugin::class);
    $disable->handle($plugin);

    $plugin->refresh();
    expect($plugin->is_enabled)->toMatchConstraint($this->isFalse());
    expect($routes)->not->toBeFile();
});

test('can discovery plugins', function () {
    $plugin = vitoPestUnitPluginsPluginTestCreateFakePlugin();

    expect($plugin)->not->toBeNull();
    expect($plugin->namespace)->toMatchConstraint($this->equalTo('App\\Vito\\Plugins\\ExampleUser\\ExampleRepo\\Plugin'));
    expect($plugin->is_installed)->toMatchConstraint($this->isFalse());
    expect($plugin->is_enabled)->toMatchConstraint($this->isFalse());
});

test('install invalid plugin raises error', function () {
    $plugin = vitoPestUnitPluginsPluginTestCreateFakePlugin();

    $install = app(InstallPlugin::class);
    $this->assertThrows(fn () => $install->handle($plugin));

    $plugin->refresh();
    $errors = PluginError::where('plugin_id', $plugin->id)->get();

    expect($plugin->is_installed)->toMatchConstraint($this->isFalse());
    expect($errors)->toHaveCount(1);
});

test('can remove local plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestCreateFakePlugin();
    $folder = $plugin->folder;
    $path = vitoPestUnitPluginsPluginTestGetPluginPath($plugin);

    $uninstall = app(UninstallPlugin::class);
    $uninstall->handle($plugin);

    $plugin = Plugin::where('folder', $folder)->first();
    expect($plugin)->toMatchConstraint($this->isNull());
    expect(File::isDirectory($path))->toMatchConstraint($this->IsFalse());
});

test('can uninstall plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();
    $path = vitoPestUnitPluginsPluginTestGetPluginPath($plugin);

    $plugin->is_enabled = false;
    $plugin->save();

    $folder = $plugin->folder;
    $routes = vitoPestUnitPluginsPluginTestCacheRoutes();

    $uninstall = app(UninstallPlugin::class);
    $uninstall->handle($plugin);

    $plugin = Plugin::where('folder', $folder)->first();
    expect($plugin)->toMatchConstraint($this->isNull());
    expect(File::isDirectory($path))->toMatchConstraint($this->IsFalse());
    expect($routes)->not->toBeFile();
});

test('cannot uninstall enabled plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();
    $path = vitoPestUnitPluginsPluginTestGetPluginPath($plugin);

    $plugin->is_enabled = true;
    $plugin->save();

    $uninstall = app(UninstallPlugin::class);

    $this->assertThrows(fn () => $uninstall->handle($plugin));

    $plugin->refresh();
    expect($plugin->is_enabled)->toMatchConstraint($this->isTrue());
    expect($plugin->is_installed)->toMatchConstraint($this->isTrue());
    expect(File::isDirectory($path))->toMatchConstraint($this->isTrue());
});

test('cannot enable enabled plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();

    $plugin->is_enabled = true;
    $plugin->save();

    $enable = app(EnablePlugin::class);

    $this->assertThrows(fn () => $enable->handle($plugin));

    $plugin->refresh();
    expect($plugin->is_enabled)->toMatchConstraint($this->isTrue());
    expect($plugin->is_installed)->toMatchConstraint($this->isTrue());
});

test('cannot disable disabled plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();

    $plugin->is_enabled = false;
    $plugin->save();

    $disable = app(DisablePlugin::class);

    $this->assertThrows(fn () => $disable->handle($plugin));

    $plugin->refresh();
    expect($plugin->is_enabled)->toMatchConstraint($this->isFalse());
    expect($plugin->is_installed)->toMatchConstraint($this->isTrue());
});

test('install method called', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallExamplePlugin();

    $installer = app(InstallPlugin::class);
    $installer->handle($plugin);

    $implementation = app(GetPluginInstance::class)->handle($plugin);
    $methods = $implementation->getMethods();

    expect($methods)->toMatchConstraint($this->arrayHasKey('install'));
    expect($methods)->toHaveCount(1);
    expect($methods['install'])->toMatchConstraint($this->equalTo(1));
});

test('enable method called', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallExamplePlugin();
    $plugin->is_installed = true;
    $plugin->save();

    $action = app(EnablePlugin::class);
    $action->handle($plugin);

    $implementation = app(GetPluginInstance::class)->handle($plugin);
    $methods = $implementation->getMethods();

    expect($methods)->toMatchConstraint($this->arrayHasKey('enable'));
    expect($methods)->toHaveCount(1);
    expect($methods['enable'])->toMatchConstraint($this->equalTo(1));
});

test('disable method called', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallExamplePlugin();
    $plugin->is_installed = true;
    $plugin->is_enabled = true;
    $plugin->save();

    $action = app(DisablePlugin::class);
    $action->handle($plugin);

    $implementation = app(GetPluginInstance::class)->handle($plugin);
    $methods = $implementation->getMethods();

    expect($methods)->toMatchConstraint($this->arrayHasKey('disable'));
    expect($methods)->toHaveCount(1);
    expect($methods['disable'])->toMatchConstraint($this->equalTo(1));
});

test('boot method called for enabled plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallExamplePlugin();
    $plugin->is_installed = true;
    $plugin->is_enabled = true;
    $plugin->save();

    Route::setRoutes(new RouteCollection);

    $action = app(BootPlugins::class);
    $action->handle();

    $implementation = app(GetPluginInstance::class)->handle($plugin);
    $methods = $implementation->getMethods();

    expect($methods)->toMatchConstraint($this->arrayHasKey('boot'));
    expect($methods)->toHaveCount(1);
    expect($methods['boot'])->toMatchConstraint($this->equalTo(1));
    expect(Route::has('example-plugin'))->toBeTrue();
});

test('boot method not called for disabled plugin', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallExamplePlugin();
    $plugin->is_installed = true;
    $plugin->is_enabled = false;
    $plugin->save();

    $action = app(BootPlugins::class);
    $action->handle();

    $implementation = app(GetPluginInstance::class)->handle($plugin);
    $methods = $implementation->getMethods();

    expect($methods)->toHaveCount(0);
});

test('plugin that fails to boot is disabled and its cached routes are cleared', function () {
    $plugin = vitoPestUnitPluginsPluginTestCreateFakePlugin();
    $plugin->update(['is_installed' => true, 'is_enabled' => true]);
    $routes = app()->getCachedRoutesPath();
    expect($routes)->toBeFile();

    app(BootPlugins::class)->handle();

    expect($plugin->refresh()->is_enabled)->toBeFalse();
    expect($routes)->not->toBeFile();
});

test('updating a plugin clears the cached routes', function () {
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();
    $plugin->update(['is_enabled' => true]);
    $routes = vitoPestUnitPluginsPluginTestCacheRoutes();

    app(UpdateGithubPlugin::class)->handle($plugin);

    expect($plugin->refresh()->is_enabled)->toBeTrue();
    expect($routes)->not->toBeFile();
});

test('github install is rejected in demo mode before downloading', function () {
    config(['app.demo' => true]);

    $download = Mockery::mock(DownloadRelease::class);
    $download->shouldNotReceive('handle');
    app()->instance(DownloadRelease::class, $download);

    expect(fn () => app(InstallGithubPlugin::class)->handle(test()->repoUrl))
        ->toThrow(Exception::class, 'Plugins are disabled in demo mode.');

    expect(Plugin::query()->count())->toBe(0);
});

dataset('github plugin urls', [
    'name ending in t' => ['https://github.com/acme/vito-audit', 'vito-audit'],
    'name ending in t with a .git suffix' => ['https://github.com/acme/toolkit.git', 'toolkit'],
    'name ending in git with a .git suffix' => ['https://github.com/acme/vito-backup-git.git', 'vito-backup-git'],
]);

test('github install only strips a .git suffix from the repository name', function (string $url, string $repo) {
    $releaseInfo = Mockery::mock(GetReleaseInfo::class);
    $releaseInfo->shouldReceive('handle')->once()->with('acme', $repo)->andReturnNull();
    app()->instance(GetReleaseInfo::class, $releaseInfo);

    expect(fn () => app(InstallGithubPlugin::class)->handle($url))
        ->toThrow(Exception::class, 'Plugin has no released versions');
})->with('github plugin urls');

test('update checks only strip a .git suffix from the repository name', function (string $url, string $repo) {
    $plugin = Plugin::query()->create([
        'repo' => $url,
        'username' => 'acme',
        'folder' => 'Acme/VitoAudit',
        'version' => '1.0.0',
        'namespace' => 'App\\Vito\\Plugins\\Acme\\VitoAudit\\Plugin',
        'is_installed' => true,
        'is_enabled' => true,
    ]);

    $releaseInfo = Mockery::mock(GetReleaseInfo::class);
    $releaseInfo->shouldReceive('handle')->once()->with('acme', $repo)
        ->andReturn(vitoPestUnitPluginsPluginTestCreateTestReleaseDto('1.0.1', $repo));
    app()->instance(GetReleaseInfo::class, $releaseInfo);

    app(CheckForUpdates::class)->handle();

    expect($plugin->fresh()->updates_available)->toBeTrue();
})->with('github plugin urls');

test('navigation items accept an order from 0 to 950', function (int $order) {
    RegisterNavigationItem::make('item')->order($order)->register();

    expect(RegisterNavigationItem::get()['item']['order'])->toBe($order);
})->with([0, 950]);

test('navigation items reject an order outside 0 to 950', function (int $order) {
    expect(fn () => RegisterNavigationItem::make('item')->order($order)->register())
        ->toThrow(RuntimeException::class, 'between 0 and 950');

    expect(RegisterNavigationItem::get())->toBe([]);
})->with([-1, 951]);

test('navigation items reject a duplicate name', function () {
    RegisterNavigationItem::make('item')->register();

    expect(fn () => RegisterNavigationItem::make('item')->register())
        ->toThrow(RuntimeException::class, 'already exists');
});

test('booting plugins clears navigation items left in the config', function () {
    RegisterNavigationItem::make('stale')->register();
    app(PluginCache::class)->clear();

    app(BootPlugins::class)->handle();

    expect(RegisterNavigationItem::get())->toBe([]);
});

test('a plugin that fails to boot leaves no navigation item and clears the bootstrap version', function () {
    $working = vitoPestUnitPluginsPluginTestCreateEnabledPlugin(NavigationPlugin::class);
    $failing = vitoPestUnitPluginsPluginTestCreateEnabledPlugin(FailingNavigationPlugin::class);
    app(PluginCache::class)->clear();
    Cache::forever(GetBootstrap::VERSION_CACHE_KEY, 'stale');

    app(BootPlugins::class)->handle();

    expect(array_keys(RegisterNavigationItem::get()))->toBe(['working']);
    expect($working->fresh()->is_enabled)->toBeTrue();
    expect($failing->fresh()->is_enabled)->toBeFalse();
    expect(PluginError::where('plugin_id', $failing->id)->count())->toBe(1);
    expect(Cache::has(GetBootstrap::VERSION_CACHE_KEY))->toBeFalse();
});

test('a plugin that fails to boot leaves no mail provider', function () {
    $failing = vitoPestUnitPluginsPluginTestCreateEnabledPlugin(FailingMailProviderPlugin::class);
    app(PluginCache::class)->clear();

    app(BootPlugins::class)->handle();

    expect(array_keys(config('mail-provider.providers')))->toBe(['smtp']);
    expect($failing->fresh()->is_enabled)->toBeFalse();
});

test('updating a github plugin clears the bootstrap version', function () {
    Http::fake();
    $plugin = vitoPestUnitPluginsPluginTestInstallDemoPlugin();
    Cache::forever(GetBootstrap::VERSION_CACHE_KEY, 'stale');

    app(UpdateGithubPlugin::class)->handle($plugin);

    expect(Cache::has(GetBootstrap::VERSION_CACHE_KEY))->toBeFalse();
});
