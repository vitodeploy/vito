<?php

namespace App\Jobs\Site;

use App\DTOs\SocketEventDTO;
use App\Enums\DeploymentStatus;
use App\Events\SocketEvent;
use App\Facades\Notifier;
use App\Http\Resources\DeploymentResource;
use App\Models\Deployment;
use App\Notifications\DeploymentCompleted;
use App\SiteTypes\AbstractProxiedSiteType;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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
            $this->deployment->previous_deployment_id = $site->deployments()->where('active', true)->whereNotNull('release')->value('id');
            $this->deployment->save();
            $this->deployment->site->server->ssh($site->user)->exec(
                view('ssh.modern-deployment.release', [
                    'basePath' => $site->basePath(),
                    'releasePath' => $this->deployment->path(),
                ]),
                'release',
                $site->id
            );
            $this->deployment->activate();
            $type = $site->type();
            if ($type instanceof AbstractProxiedSiteType) {
                $type->afterReleaseRestore($this->deployment);
            }
            $this->deployment->status = DeploymentStatus::FINISHED;
            $this->deployment->save();
            $this->broadcastDeploymentUpdate();
        });
    }

    public function failed(Exception $e): void
    {
        $site = $this->deployment->site;

        $this->deployment->status = DeploymentStatus::FAILED;
        $this->deployment->save();
        $this->deployment->log?->write("Rollback failed: {$e->getMessage()}");
        $this->broadcastDeploymentUpdate();
        Notifier::send($site, new DeploymentCompleted($this->deployment, $site));

        $current = $site->deployments()->find($this->deployment->fresh()->previous_deployment_id);
        if ($current) {
            $this->deployment->site->server->ssh($site->user)->exec(
                view('ssh.modern-deployment.release', [
                    'basePath' => $site->basePath(),
                    'releasePath' => $current->path(),
                ]),
                'release',
                $site->id
            );
            try {
                $current->activate();
                $type = $site->type();
                if ($type instanceof AbstractProxiedSiteType) {
                    $type->afterReleaseRestore($current);
                }
            } catch (Exception $recovery) {
                $this->deployment->log?->write("Rollback recovery failed: {$recovery->getMessage()}");

                throw $recovery;
            }
        }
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
