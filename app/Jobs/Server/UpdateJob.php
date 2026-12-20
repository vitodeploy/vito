<?php

namespace App\Jobs\Server;

use App\Actions\Server\RebootServer;
use App\Actions\Server\Security\ManageUpdateApproval;
use App\DTOs\SocketEventDTO;
use App\Events\SocketEvent;
use App\Exceptions\SSHError;
use App\Facades\Notifier;
use App\Http\Resources\ServerResource;
use App\Models\Server;
use App\Models\ServerLog;
use App\Notifications\ServerAutoUpdateCompleted;
use App\Notifications\ServerUpdateFailed;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class UpdateJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    protected bool $notify = false;

    protected ?bool $kernelConfirmed = null;

    protected ?int $projectId = null;

    public function __construct(protected Server $server, bool $notify = false, ?bool $kernelConfirmed = null)
    {
        $this->notify = $notify;
        $this->kernelConfirmed = $kernelConfirmed;
        $this->projectId = $server->project_id;
    }

    public function handle(): void
    {
        $this->run("server-{$this->server->id}", function () {
            $runLock = $this->server->updateRunLock();
            if (! $runLock->get()) {
                throw new LockTimeoutException;
            }

            try {
                $this->update();
            } finally {
                $runLock->release();
            }
        });
    }

    private function update(): void
    {
        if ($this->projectId !== null && $this->server->refresh()->project_id !== $this->projectId) {
            ServerLog::log($this->server, 'update-skipped', 'The server moved to another project before the update started.');
            $this->server->checkConnection();
            $this->broadcastServerUpdate();

            return;
        }

        $approvals = app(ManageUpdateApproval::class)->consume($this->server, $this->kernelConfirmed !== false);
        try {
            $result = $this->server->os()->upgrade($approvals['held_back'], $approvals['kernel']);
        } catch (Throwable $e) {
            rescue(fn () => app(ManageUpdateApproval::class)->restore($this->server, $approvals));
            throw $e;
        }

        try {
            $this->server->recordSkippedUpdates($result['skipped'], [...$approvals['held_back'], ...$approvals['kernel']]);
        } catch (LockTimeoutException $e) {
            ServerLog::log($this->server, 'record-skipped-updates-failed', $e->getMessage());
        }

        $this->server->checkConnection();

        try {
            $this->server->checkForUpdates();
        } catch (SSHError|LockTimeoutException $e) {
            ServerLog::log($this->server, 'check-for-updates-failed', $e->getMessage());
            try {
                $this->server->forgetInstalledUpdates(array_values(array_diff(
                    [...array_keys($approvals['held_back']), ...array_keys($approvals['kernel'])],
                    array_keys($result['skipped']),
                )));
            } catch (LockTimeoutException) {
                $this->server->refresh();
            }
            CheckForUpdatesJob::dispatch($this->server)->onQueue('ssh')->delay(now()->addMinutes(5));
        }

        $kernelUpdatesRemaining = $this->server->kernel_updates;
        $this->broadcastServerUpdate();

        if ($this->notify && ($result['upgraded'] > 0 || $result['reboot_required'])) {
            Notifier::send($this->server, new ServerAutoUpdateCompleted(
                $this->server,
                $result['upgraded'],
                $kernelUpdatesRemaining,
                $result['reboot_required'],
            ));
        }

        if ($result['kernel_upgraded'] > 0 && $this->server->refresh()->project_id === $approvals['project_id']) {
            app(RebootServer::class)->reboot($this->server);
        }
    }

    public function failed(Exception $e): void
    {
        Notifier::send($this->server, new ServerUpdateFailed($this->server));
        $this->server->checkConnection();
        $this->broadcastServerUpdate();

        ServerLog::log(
            $this->server,
            'update-server-failed',
            $e->getMessage()
        );
    }

    private function broadcastServerUpdate(): void
    {
        $this->server->refresh();

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $this->server->project_id,
            type: 'server.updated',
            data: new ServerResource($this->server),
        ));
    }
}
