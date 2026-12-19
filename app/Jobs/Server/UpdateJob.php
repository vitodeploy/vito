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

    public function __construct(protected Server $server, protected bool $notify = false, protected ?bool $kernelConfirmed = null) {}

    public function handle(): void
    {
        $this->run("server-{$this->server->id}", function () {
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

            if ($result['kernel_upgraded'] > 0) {
                try {
                    $this->server->withPackageUpdatesLock(function () use ($approvals): void {
                        if ($this->server->project_id === $approvals['project_id']) {
                            app(RebootServer::class)->reboot($this->server);
                        }
                    });
                } catch (LockTimeoutException $e) {
                    ServerLog::log($this->server, 'reboot-after-update-skipped', $e->getMessage());
                }
            }
        });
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
