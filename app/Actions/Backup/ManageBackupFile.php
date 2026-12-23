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
     * as a backup and expires once it is no longer among the latest runs. A
     * file whose restore failed may be missing in storage, so it doesn't count
     * either, but only newer backups expire it.
     */
    public function deleteExpired(BackupFile $latest): void
    {
        $backup = $latest->backup()->firstOrFail();
        $keep = max(1, $backup->keep_backups);

        $runs = $backup->files()
            ->whereNotIn('status', [
                BackupFileStatus::CREATING,
                BackupFileStatus::DELETING,
                BackupFileStatus::DELETE_FAILED,
            ])
            ->with('backup')
            ->orderByDesc('id')
            ->get();

        $expired = $runs->skip($keep)->reject(fn (BackupFile $file): bool => $file->isAvailable());

        if ($latest->isAvailable()) {
            $oldestKept = $runs
                ->whereIn('status', [BackupFileStatus::CREATED, BackupFileStatus::RESTORED])
                ->skip($keep - 1)
                ->first();

            $expired = $expired->concat($runs->filter(
                fn (BackupFile $file): bool => $oldestKept && $file->isAvailable() && $file->id < $oldestKept->id
            ));
        }

        $expired->each(fn (BackupFile $file) => $this->delete($file));
    }

    /**
     * @throws ValidationException
     */
    public function deleteNow(BackupFile $file): void
    {
        $status = $this->claim($file);

        if ($status === null) {
            throw ValidationException::withMessages([
                'backup' => __('This backup file is in use, so it cannot be deleted now.'),
            ]);
        }

        $file->deleteFile($status === BackupFileStatus::FAILED);
    }

    /**
     * Also takes unfinished runs and deletions that were cut off, because the
     * whole backup goes. A file being restored stays. DeleteJob holds the lock
     * of RunJob, so an unfinished run isn't uploading and counts as failed.
     */
    public function deleteWithBackup(BackupFile $file): void
    {
        $status = $this->claim($file, []);

        if ($status !== null) {
            $file->deleteFile(in_array($status, [BackupFileStatus::CREATING, BackupFileStatus::FAILED], true));
        }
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

        $status = $this->claim($file);

        if ($status === null) {
            return;
        }

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($file),
        ));

        dispatch(new DeleteFileJob($file, $status === BackupFileStatus::FAILED))->onQueue('ssh');
    }

    /**
     * Claims the file in one query, so it is never deleted while it is in use,
     * and returns the status it had, or null when it could not be claimed.
     *
     * @param  array<int, BackupFileStatus>  $refused
     */
    private function claim(
        BackupFile $file,
        array $refused = [BackupFileStatus::CREATING, BackupFileStatus::DELETING],
    ): ?BackupFileStatus {
        $status = $file->fresh()?->status;

        $claimed = BackupFile::query()
            ->whereKey($file->id)
            ->where('status', $status)
            ->whereNotIn('status', $refused)
            ->whereNot(fn (Builder $query) => $query
                ->where('status', BackupFileStatus::RESTORING)
                ->where('updated_at', '>=', BackupFile::staleBefore()))
            ->update([
                'status' => BackupFileStatus::DELETING,
                'message' => null,
            ]);

        if ($claimed === 0) {
            return null;
        }

        $file->refresh();

        return $status;
    }
}
