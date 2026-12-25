<?php

namespace App\Jobs\Component;

use App\Actions\Component\InstallComponent;
use App\Actions\Component\SyncComponentCapabilities;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncComponentCapabilitiesJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public function __construct(protected int $componentId, protected int $serverId)
    {
        $this->onQueue('ssh');
    }

    public function handle(): void
    {
        $this->run("server-{$this->serverId}", fn () => app(SyncComponentCapabilities::class)->handle($this->componentId));
    }

    public function failed(Exception $e): void
    {
        app(InstallComponent::class)->failed($this->componentId, $e);
    }
}
