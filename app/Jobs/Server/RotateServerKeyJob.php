<?php

namespace App\Jobs\Server;

use App\Actions\Server\RotateServerKey;
use App\Models\Server;
use App\Traits\UniqueQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RotateServerKeyJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public function __construct(
        protected Server $server,
        protected bool $finish = false,
        protected bool $force = false,
    ) {}

    public function handle(): void
    {
        $this->run("server-{$this->server->id}", function (): void {
            $this->finish
                ? app(RotateServerKey::class)->finish($this->server)
                : app(RotateServerKey::class)->rotate($this->server, $this->force);
        });
    }

    public function failed(Throwable $e): void
    {
        app(RotateServerKey::class)->remember($this->server, ['error' => $e->getMessage()]);
    }
}
