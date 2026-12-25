<?php

namespace App\Console\Commands;

use App\Actions\Backup\BroadcastBackupUpdate;
use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Enums\BackupStatus;
use App\Events\SocketEvent;
use App\Facades\Notifier;
use App\Http\Resources\BackupFileResource;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Notifications\BackupFailed;
use App\Notifications\FailedToDeleteBackupFileFromProvider;
use App\Notifications\RestoreFailed;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ReconcileBackupsCommand extends Command
{
    protected $signature = 'backups:reconcile';

    protected $description = 'Fail backup files stuck in a transient state after an interrupted job';

    public function handle(): void
    {
        $threshold = BackupFile::staleBefore();
        $files = 0;
        $backups = 0;

        BackupFile::query()
            ->whereIn('status', [
                BackupFileStatus::CREATING,
                BackupFileStatus::RESTORING,
                BackupFileStatus::DELETING,
            ])
            ->where('updated_at', '<', $threshold)
            ->whereHas('backup.server')
            ->with('backup.server', 'backup.storage')
            ->chunkById(100, function ($chunk) use (&$files, $threshold): void {
                /** @var BackupFile $file */
                foreach ($chunk as $file) {
                    if ($this->reconcile($file, $threshold)) {
                        $files++;
                    }
                }
            });

        Backup::query()
            ->where('status', BackupStatus::DELETING)
            ->where('updated_at', '<', $threshold)
            ->whereHas('server')
            ->with('server')
            ->chunkById(100, function ($chunk) use (&$backups, $threshold): void {
                /** @var Backup $backup */
                foreach ($chunk as $backup) {
                    $reconciled = Backup::query()
                        ->whereKey($backup->id)
                        ->where('status', BackupStatus::DELETING)
                        ->where('updated_at', '<', $threshold)
                        ->update(['status' => null]);

                    if ($reconciled === 0) {
                        continue;
                    }

                    $backups++;

                    app(BroadcastBackupUpdate::class)->broadcast($backup->refresh());
                }
            });

        $this->info("{$files} stuck backup files and {$backups} backups reconciled");
    }

    /**
     * Updates in one query, because the file may have been deleted or restored
     * since its chunk was loaded.
     */
    private function reconcile(BackupFile $file, Carbon $threshold): bool
    {
        $server = $file->backup->server;
        $previous = $file->status;

        $reconciled = BackupFile::query()
            ->whereKey($file->id)
            ->where('status', $previous)
            ->where('updated_at', '<', $threshold)
            ->update([
                'status' => match ($previous) {
                    BackupFileStatus::RESTORING => BackupFileStatus::RESTORE_FAILED,
                    BackupFileStatus::DELETING => BackupFileStatus::DELETE_FAILED,
                    default => BackupFileStatus::FAILED,
                },
                'message' => __('Interrupted — no active job. Marked failed by reconciliation.'),
            ]);

        if ($reconciled === 0) {
            return false;
        }

        $file->refresh();

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($file),
        ));

        match ($previous) {
            BackupFileStatus::RESTORING => Notifier::send($server, new RestoreFailed($server, $file)),
            BackupFileStatus::DELETING => Notifier::send($server, new FailedToDeleteBackupFileFromProvider($file)),
            default => Notifier::send($server, new BackupFailed($file->backup)),
        };

        return true;
    }
}
