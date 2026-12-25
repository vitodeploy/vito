<?php

namespace App\Jobs\Backup;

use App\Actions\Backup\BroadcastBackupUpdate;
use App\Actions\Backup\ManageBackupFile;
use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Events\SocketEvent;
use App\Models\Backup;
use App\Models\ServerLog;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class DeleteJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public function __construct(protected Backup $backup) {}

    public function handle(): void
    {
        $this->run("backup-{$this->backup->id}", function () {
            $projectId = $this->backup->server->project_id;
            $backupId = $this->backup->id;

            foreach ($this->backup->files as $file) {
                app(ManageBackupFile::class)->deleteWithBackup($file);
            }

            $remaining = $this->backup->files()->count();

            if ($remaining > 0) {
                ServerLog::log(
                    $this->backup->server,
                    'delete-backup-incomplete',
                    "Backup #{$backupId} stays because {$remaining} of its files are in use or could not be deleted."
                );
                $this->backup->status = null;
                $this->backup->save();

                app(BroadcastBackupUpdate::class)->broadcast($this->backup);

                return;
            }

            $this->backup->delete();

            SocketEvent::dispatch(new SocketEventDTO(
                projectId: $projectId,
                type: 'backup.deleted',
                data: ['id' => $backupId],
            ));
        });
    }

    /**
     * Leaves a file alone whose own deletion started a moment before this one.
     */
    public function failed(Exception $e): void
    {
        ServerLog::log($this->backup->server, 'delete-backup-failed', $e->getMessage());

        if ($this->backup->exists) {
            $startedAt = $this->backup->getRawOriginal('updated_at');

            DB::transaction(function () use ($startedAt): void {
                $this->backup->status = null;
                $this->backup->save();
                $this->backup->files()
                    ->where('status', BackupFileStatus::DELETING)
                    ->where(fn (Builder $query) => $query
                        ->where('updated_at', '>=', $startedAt)
                        ->orWhere('updated_at', '<', now()->subSeconds($this->lockSeconds())))
                    ->update(['status' => BackupFileStatus::DELETE_FAILED]);
            });

            app(BroadcastBackupUpdate::class)->broadcast($this->backup);
        }
    }
}
