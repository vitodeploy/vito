<?php

namespace App\Actions\Plugins;

use App\Actions\Bootstrap\GetBootstrap;
use App\Models\PluginError;
use App\Plugins\RegisterNavigationItem;
use Illuminate\Support\Facades\Route;
use Throwable;

final readonly class BootPlugins
{
    public function __construct(
        private GetPluginInstance $getInstance,
        private PluginCache $cache,
    ) {}

    public function handle(): void
    {
        config([RegisterNavigationItem::CONFIG_KEY => []]);

        $plugins = $this->cache->get();
        $booted = [];

        foreach ($plugins as $plugin) {
            $navigationItems = RegisterNavigationItem::get();
            $mailProviders = config('mail-provider.providers');

            try {
                $instance = $this->getInstance->handle($plugin);
                $instance->boot();
                $booted[] = $plugin;
            } catch (Throwable $exception) {
                config([RegisterNavigationItem::CONFIG_KEY => $navigationItems]);
                config(['mail-provider.providers' => $mailProviders]);
                $plugin->is_enabled = false;
                $plugin->save();
                PluginError::createFromException($exception, $plugin);
                GetBootstrap::forgetVersion();
            }
        }

        if (count($booted) < count($plugins)) {
            $this->cache->set(collect($booted));
            $this->cache->clearRoutes();
        }

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
}
