<?php

namespace App\Actions\Backup;

use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Events\SocketEvent;
use App\Http\Resources\BackupFileResource;
use App\Jobs\Backup\DeleteFileJob;
use App\Models\BackupFile;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ManageBackupFile
{
    /**
     * Only a stored backup expires older backups. A failed entry never counts
     * as a backup and expires once it is no longer among the latest runs.
     */
    public function deleteExpired(BackupFile $latest): void
    {
        $backup = $latest->backup()->firstOrFail();

        $runs = $backup->files()
            ->whereNotIn('status', [
                BackupFileStatus::CREATING,
                BackupFileStatus::DELETING,
                BackupFileStatus::DELETE_FAILED,
            ])
            ->with('backup')
            ->orderByDesc('id')
            ->get();

        $expired = $runs->skip($backup->keep_backups)->reject(fn (BackupFile $file): bool => $file->isAvailable());

        if ($latest->isAvailable()) {
            $expired = $expired->concat(
                $runs->filter(fn (BackupFile $file): bool => $file->isAvailable())->skip($backup->keep_backups)
            );
        }

        $expired->each(fn (BackupFile $file) => $this->delete($file));
    }

    /**
     * @throws ValidationException
     */
    public function deleteNow(BackupFile $file): void
    {
        $failedRun = $file->status === BackupFileStatus::FAILED;

        if (! $this->claim($file)) {
            throw ValidationException::withMessages([
                'backup' => __('This backup file is in use, so it cannot be deleted now.'),
            ]);
        }

        $file->deleteFile($failedRun);
    }

    public function delete(BackupFile $file): void
    {
        $server = Server::find($file->backup->server_id);

        if ($server === null) {
            Log::warning('Deleting orphaned backup file without a server', [
                'backup_file_id' => $file->id,
                'backup_id' => $file->backup_id,
            ]);
            $file->delete();

            return;
        }

        $failedRun = $file->status === BackupFileStatus::FAILED;

        if (! $this->claim($file)) {
            return;
        }

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($file),
        ));

        dispatch(new DeleteFileJob($file, $failedRun))->onQueue('ssh');
    }

    /**
     * Claims the file in one query, so it is deleted once and never while it
     * is being created or restored.
     */
    private function claim(BackupFile $file): bool
    {
        $claimed = BackupFile::query()
            ->whereKey($file->id)
            ->whereNotIn('status', [BackupFileStatus::CREATING, BackupFileStatus::DELETING])
            ->whereNot(fn (Builder $query) => $query
                ->where('status', BackupFileStatus::RESTORING)
                ->where('updated_at', '>=', BackupFile::staleBefore()))
            ->update([
                'status' => BackupFileStatus::DELETING,
                'message' => null,
            ]);

        if ($claimed === 0) {
            return false;
        }

        $file->refresh();

        return true;
    }
}
