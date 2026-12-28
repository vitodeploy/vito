<?php

namespace App\Jobs\Backup;

use App\Actions\Backup\BroadcastBackupUpdate;
use App\Actions\Backup\ManageBackupFile;
use App\Actions\Backup\RunBackup;
use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Enums\BackupType;
use App\Events\SocketEvent;
use App\Exceptions\StorageFileNotFound;
use App\Facades\Notifier;
use App\Http\Resources\BackupFileResource;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\ServerLog;
use App\Notifications\BackupFailed;
use App\Services\Database\Database;
use App\Traits\UniqueQueue;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RunJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public int $timeout;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        protected BackupFile $file,
        protected Backup $backup,
    ) {
        $this->timeout = max(300, (int) config('core.backup_run_timeout'));
    }

    protected function lockSeconds(): int
    {
        return $this->timeout + 60;
    }

    public function handle(): void
    {
        $this->run("backup-{$this->backup->id}", function () {
            if ($this->backup->isBeingDeleted()) {
                $this->release(30);

                return;
            }

            $this->isStored()
                ? app(ManageBackupFile::class)->deleteTempFile($this->file)
                : $this->store();

            app(ManageBackupFile::class)->deleteExpired($this->file);
        });
    }

    private function isStored(): bool
    {
        return ! in_array($this->file->status, [BackupFileStatus::CREATING, BackupFileStatus::FAILED], true);
    }

    /**
     * A deletion of the backup that storage refused has marked a waiting run
     * as failed, so it is marked as running again before it uploads. The
     * status is also set here for plugins that bring their own runBackup().
     */
    private function store(): void
    {
        if ($this->file->status === BackupFileStatus::FAILED) {
            $this->file->status = BackupFileStatus::CREATING;
            $this->file->message = null;
            $this->file->save();
            $this->broadcastFileUpdate();
        }

        if ($this->backup->type === BackupType::DATABASE) {
            $service = $this->backup->database->service ?? throw new RuntimeException('The database service of this database is no longer installed.');
            /** @var Database $databaseHandler */
            $databaseHandler = $service->handler();
            $databaseHandler->runBackup($this->file);
        }

        if ($this->backup->type === BackupType::FILE) {
            app(RunBackup::class)->compressAndUploadFile($this->file, $this->backup);
        }

        $this->file->status = BackupFileStatus::CREATED;
        $this->file->message = null;
        $this->file->save();
        $this->broadcastFileUpdate();
        app(BroadcastBackupUpdate::class)->broadcast($this->backup);
    }

    /**
     * An error after the backup was stored, such as a worker dying before it
     * finished the job, must not turn a good backup into a failed one. Older
     * backups still have to be deleted then.
     */
    public function failed(Exception $e): void
    {
        if ($this->isStored()) {
            $this->broadcastFileUpdate();
            app(BroadcastBackupUpdate::class)->broadcast($this->backup);
            ServerLog::log($this->backup->server, 'finish-backup-failed', $e->getMessage());
            app(ManageBackupFile::class)->deleteTempFile($this->file);
            app(ManageBackupFile::class)->deleteExpired($this->file);

            return;
        }

        $this->file->status = BackupFileStatus::FAILED;
        $this->file->message = Str::limit($e->getMessage(), 1000);
        $this->file->save();
        app(BroadcastBackupUpdate::class)->broadcast($this->backup);
        $this->broadcastFileUpdate();
        ServerLog::log($this->backup->server, 'run-backup-failed', $e->getMessage());

        try {
            Notifier::send($this->backup->server, new BackupFailed($this->backup));
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Also deletes what a broken upload left in storage, so that a full disk
     * doesn't stay full.
     */
    private function cleanup(): void
    {
        app(ManageBackupFile::class)->deleteTempFile($this->file);

        try {
            $this->backup->storage->provider()->ssh($this->backup->server)->delete($this->file->path());
        } catch (StorageFileNotFound) {
            return;
        } catch (Throwable $e) {
            ServerLog::log($this->backup->server, 'cleanup-failed-backup', $e->getMessage());
        }
    }

    private function broadcastFileUpdate(): void
    {
        $this->file->refresh();

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $this->file->backup->server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($this->file),
        ));
    }
}
