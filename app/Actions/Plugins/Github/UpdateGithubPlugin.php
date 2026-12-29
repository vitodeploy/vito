<?php

namespace App\Actions\Plugins\Github;

use App\Actions\Bootstrap\GetBootstrap;
use App\DTOs\SocketEventDTO;
use App\Events\SocketEvent;
use App\Models\Plugin;
use Exception;

final readonly class UpdateGithubPlugin
{
    public function __construct(
        private InstallGithubPlugin $installPlugin,
    ) {}

    /**
     * @throws Exception
     */
    public function handle(Plugin $plugin): void
    {
        $this->installPlugin->handle($plugin->repo, $plugin);

        rescue(fn () => opcache_reset(), report: false);

        GetBootstrap::forgetVersion();
        $newVersion = app(GetBootstrap::class)->computeVersion();
        SocketEvent::dispatch(new SocketEventDTO(0, 'bootstrap.invalidated', ['version' => $newVersion]));
    }
}
