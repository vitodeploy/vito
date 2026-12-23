<?php

namespace App\Jobs\Site;

use App\Actions\Site\ReloadSitePhpFpm;
use App\DTOs\SocketEventDTO;
use App\Enums\DeploymentStatus;
use App\Events\SocketEvent;
use App\Facades\Notifier;
use App\Http\Resources\DeploymentResource;
use App\Models\Deployment;
use App\Models\Site;
use App\Notifications\DeploymentCompleted;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RollbackJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public function __construct(
        protected Deployment $deployment,
    ) {
        $this->onQueue('ssh');
    }

    public function handle(): void
    {
        $site = $this->deployment->site;

        $this->run("site-{$site->id}", function () use ($site) {
            $current = $site->deployments()->where('active', 1)->whereNotNull('release')->first();

            try {
                $this->switchRelease($site, $this->deployment);
                app(ReloadSitePhpFpm::class)->reloadAfterRelease($site, $this->deployment->log);
                $this->deployment->activate();
            } catch (Throwable $e) {
                if ($current) {
                    try {
                        $this->switchRelease($site, $current);
                        app(ReloadSitePhpFpm::class)->reloadAfterRestore($site, $this->deployment->log);
                        $current->activate();
                    } catch (Throwable $restoreError) {
                        report($restoreError);
                        $this->deployment->log?->write('Failed to restore release '.$current->release.': '.$restoreError->getMessage());
                    }
                }

                throw $e;
            }

            $this->deployment->status = DeploymentStatus::FINISHED;
            $this->deployment->save();
            $this->broadcastDeploymentUpdate();
        });
    }

    private function switchRelease(Site $site, Deployment $release): void
    {
        $site->server->ssh($site->user)->exec(
            view('ssh.modern-deployment.release', [
                'basePath' => $site->basePath(),
                'releasePath' => $release->path(),
            ]),
            'release',
            $site->id
        );
    }

    public function failed(Exception $e): void
    {
        $site = $this->deployment->site;

        $this->deployment->status = DeploymentStatus::FAILED;
        $this->deployment->save();
        $this->deployment->log?->write("Rollback failed: {$e->getMessage()}");
        $this->broadcastDeploymentUpdate();
        Notifier::send($site, new DeploymentCompleted($this->deployment, $site));
    }

    private function broadcastDeploymentUpdate(): void
    {
        $this->deployment->refresh();

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $this->deployment->site->server->project_id,
            type: 'deployment.updated',
            data: new DeploymentResource($this->deployment),
        ));
    }
}
