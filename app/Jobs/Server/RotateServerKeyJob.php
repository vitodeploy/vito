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

    protected ?string $rotatedAt = null;

    protected bool $whenDue = false;

    public function __construct(
        protected Server $server,
        protected bool $finish = false,
        protected bool $force = false,
        bool $whenDue = false,
    ) {
        $this->whenDue = $whenDue;
        $this->rotatedAt = app(RotateServerKey::class)->rotatedAt($server);
    }

    public function handle(): void
    {
        $this->run("server-{$this->server->id}", function (): void {
            $rotate = app(RotateServerKey::class);

            if ($this->finish) {
                $server = $this->server->refresh();
                if ($this->whenDue ? $rotate->isAutomaticRemovalDue($server) : $rotate->rotatedAt($server) === $this->rotatedAt) {
                    $rotate->finish($server);
                }

                return;
            }

            $rotate->rotate($this->server, $this->force);

            if (! $rotate->isPending($this->server) && $rotate->isRemovalDue($this->server)) {
                $rotate->finish($this->server);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        app(RotateServerKey::class)->remember($this->server, [
            'error' => $e->getMessage(),
            ...($this->finish ? [] : ['held' => null]),
        ]);
    }
}
