<?php

namespace App\Actions\Backup;

use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Events\SocketEvent;
use App\Http\Resources\BackupFileResource;
use App\Jobs\Backup\DeleteFileJob;
use App\Models\BackupFile;
use App\Models\Server;
use App\Models\ServerLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManageBackupFile
{
    private const int FAILED_RUNS_PER_RUN = 10;

    /**
     * Only a stored backup expires older backups. A failed entry never counts
     * as a backup and expires once it is no longer among the latest runs. A
     * file whose restore failed may be missing in storage, so it doesn't count
     * either, but only newer backups expire it. Failed entries that storage
     * refuses to delete are tried again, a few at a time in turns, and only
     * after a run that showed that the storage works.
     */
    public function deleteExpired(BackupFile $latest): void
    {
        if (! $latest->isAvailable()) {
            return;
        }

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

        $expired = $runs->skip($keep)
            ->reject(fn (BackupFile $file): bool => $file->isAvailable())
            ->sortBy([['updated_at', 'asc'], ['id', 'asc']])
            ->take(self::FAILED_RUNS_PER_RUN);

        $oldestKept = $runs
            ->whereIn('status', [BackupFileStatus::CREATED, BackupFileStatus::RESTORED])
            ->skip($keep - 1)
            ->first();

        $expired->concat($runs->filter(
            fn (BackupFile $file): bool => $oldestKept && $file->isAvailable() && $file->id < $oldestKept->id
        ))->each(fn (BackupFile $file) => $this->delete($file));
    }

    /**
     * Uploads the finished archive. From then on the backup is usable, so
     * nothing that goes wrong later makes it a failed run.
     */
    public function store(BackupFile $file, string $size): void
    {
        $upload = $file->backup->storage->provider()->ssh($file->backup->server)->upload($file->tempPath(), $file->path());

        $file->size = is_numeric($size) ? (int) $size : ($upload['size'] ?? null);
        $file->status = BackupFileStatus::CREATED;
        $file->message = null;
        $file->save();

        $this->deleteTempFile($file);
    }

    public function deleteTempFile(BackupFile $file): void
    {
        try {
            retry(2, fn () => $file->backup->server->os()->deleteFile($file->tempPath()));
        } catch (Throwable $e) {
            ServerLog::log($file->backup->server, 'cleanup-failed-backup', $e->getMessage());
        }
    }

    /**
     * @throws ValidationException
     */
    public function deleteNow(BackupFile $file): void
    {
        if (! $this->claim($file)) {
            throw ValidationException::withMessages([
                'backup' => __('This backup file is in use, so it cannot be deleted now.'),
            ]);
        }

        $file->deleteFile();

        if ($file->exists) {
            throw ValidationException::withMessages([
                'backup' => __('Your storage could not delete this file. Its entry shows the reason.'),
            ]);
        }
    }

    /**
     * Also takes unfinished runs and deletions that were cut off, because the
     * whole backup goes. A file being restored stays. DeleteJob holds the lock
     * of RunJob, so an unfinished run isn't uploading.
     */
    public function deleteWithBackup(BackupFile $file): void
    {
        if ($this->claim($file, [])) {
            $file->deleteFile();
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

        if (! $this->claim($file)) {
            return;
        }

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($file),
        ));

        dispatch(new DeleteFileJob($file))->onQueue('ssh');
    }

    /**
     * Claims the file in one query, so it is never deleted while it is in use.
     * A run that stored nothing becomes or stays failed instead of deleting,
     * so that a deletion that is cut off doesn't make it look like a backup.
     * MySQL doesn't count a row that already had this status in the same second.
     *
     * @param  array<int, BackupFileStatus>  $refused
     */
    private function claim(
        BackupFile $file,
        array $refused = [BackupFileStatus::CREATING, BackupFileStatus::DELETING],
    ): bool {
        $status = $file->fresh()?->status;

        $claimed = BackupFile::query()
            ->whereKey($file->id)
            ->where('status', $status)
            ->whereNotIn('status', $refused)
            ->whereNot(fn (Builder $query) => $query
                ->where('status', BackupFileStatus::RESTORING)
                ->where('updated_at', '>=', BackupFile::staleBefore()))
            ->update(in_array($status, [BackupFileStatus::CREATING, BackupFileStatus::FAILED], true)
                ? ['status' => BackupFileStatus::FAILED]
                : ['status' => BackupFileStatus::DELETING, 'message' => null]);

        $current = $file->fresh();
        $repeatable = ! in_array($status, $refused, true)
            && in_array($status, [BackupFileStatus::FAILED, BackupFileStatus::DELETING], true);

        if ($claimed === 0 && (! $repeatable || $current?->status !== $status)) {
            return false;
        }

        $file->refresh();

        return true;
    }
}
