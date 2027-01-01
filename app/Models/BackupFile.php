<?php

namespace App\Models;

use App\Enums\BackupFileStatus;
use App\Enums\BackupType;
use App\Exceptions\StorageFileNotFound;
use App\Facades\Notifier;
use App\Notifications\FailedToDeleteBackupFileFromProvider;
use App\Services\Database\Clickhouse;
use App\StorageProviders\Dropbox;
use App\StorageProviders\FTP;
use App\StorageProviders\Local;
use App\StorageProviders\S3;
use App\StorageProviders\SFTP;
use Carbon\Carbon;
use Database\Factories\BackupFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property int $backup_id
 * @property string $name
 * @property ?int $size
 * @property ?string $database_engine
 * @property ?string $database_version
 * @property BackupFileStatus $status
 * @property ?string $message
 * @property ?string $restored_to
 * @property ?Carbon $restored_at
 * @property Backup $backup
 */
class BackupFile extends AbstractModel
{
    /** @use HasFactory<BackupFileFactory> */
    use HasFactory;

    protected $fillable = [
        'backup_id',
        'name',
        'size',
        'status',
        'restored_to',
        'restored_at',
    ];

    protected $casts = [
        'backup_id' => 'integer',
        'restored_at' => 'datetime',
        'status' => BackupFileStatus::class,
    ];

    public function isAvailable(): bool
    {
        return ! in_array(
            $this->status,
            [
                BackupFileStatus::CREATING,
                BackupFileStatus::FAILED,
                BackupFileStatus::DELETING,
                BackupFileStatus::DELETE_FAILED,
            ]
        );
    }

    /**
     * A backup or restore job waits up to an hour for its turn (see
     * UniqueQueue::retryUntil()), then runs up to its timeout. A file that
     * hasn't changed since then has no active job. A job keeps the timeout it
     * was queued with, so a setting below the default doesn't shorten this.
     */
    public static function staleBefore(): Carbon
    {
        return now()->subSeconds(2 * max(3600, (int) config('core.backup_run_timeout')));
    }

    /**
     * Whether the restore that claimed the file at the given time still has it.
     * A restore queued before an upgrade doesn't know the time, and may share
     * the file with another one.
     */
    public function isRestoringSince(?string $claimedAt): bool
    {
        $file = $this->fresh();

        if ($claimedAt === null) {
            return in_array($file?->status, [
                BackupFileStatus::RESTORING,
                BackupFileStatus::RESTORED,
                BackupFileStatus::RESTORE_FAILED,
            ], true);
        }

        return $file?->status === BackupFileStatus::RESTORING && $file->getRawOriginal('updated_at') === $claimedAt;
    }

    public function isLocal(): bool
    {
        return $this->backup->storage->provider === Local::id();
    }

    public static function normalizeVersion(?string $raw): ?string
    {
        if ($raw === null || ! preg_match('/\d+(\.\d+){0,2}/', trim($raw), $matches)) {
            return null;
        }

        return $matches[0];
    }

    public function restoreCompatibilityError(Database $target): ?string
    {
        $service = $target->service;
        if (! $service) {
            return 'The selected server has no database service.';
        }

        $sourceEngine = $this->database_engine ?? $this->backup->database?->service?->name;
        if ($sourceEngine && $sourceEngine !== $service->name) {
            return "The backup was taken from {$sourceEngine} and cannot be restored to a {$service->name} database.";
        }

        if ($target->server_id === $this->backup->server_id) {
            return null;
        }

        if ($this->isLocal()) {
            return 'Backups on local storage can only be restored to their original server.';
        }

        if (! $this->database_engine || ! $this->database_version) {
            return 'This backup file has no source database metadata and can only be restored to its original server.';
        }

        $targetVersion = static::normalizeVersion($service->installed_version ?: $service->version);
        if ($targetVersion === null) {
            return "Cannot determine the target server's database version.";
        }

        if (! static::versionGte($targetVersion, $this->database_version)) {
            return "The target database version ({$targetVersion}) is lower than the backup source version ({$this->database_version}).";
        }

        return null;
    }

    public static function versionGte(string $target, string $source): bool
    {
        $targetParts = explode('.', $target);
        $sourceParts = explode('.', $source);
        $length = min(count($targetParts), count($sourceParts));

        return version_compare(
            implode('.', array_slice($targetParts, 0, $length)),
            implode('.', array_slice($sourceParts, 0, $length)),
            '>='
        );
    }

    /**
     * @return BelongsTo<Backup, covariant $this>
     */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    public function tempPath(): string
    {
        return '/home/'.$this->backup->server->getSshUser().'/'.$this->name.$this->getBackupExtension();
    }

    /**
     * Apart from tempPath(), which the run may still delete after storing the backup.
     */
    public function restoreTempPath(Server $server): string
    {
        return '/home/'.$server->getSshUser().'/restore-'.$this->id.$this->getBackupExtension();
    }

    public function path(): string
    {
        $storage = $this->backup->storage;

        $backupName = $this->backup->type === BackupType::FILE
            ? basename($this->backup->path)
            : $this->backup->database->name;

        $extension = $this->getBackupExtension();

        return match ($storage->provider) {
            Dropbox::id() => '/'.$backupName.'/'.$this->name.$extension,
            S3::id(), FTP::id(), SFTP::id(), Local::id() => implode('/', [
                rtrim((string) $storage->credentials['path'], '/'),
                $backupName,
                $this->name.$extension,
            ]),
            default => '',
        };
    }

    /**
     * A failed run stays failed when storage refuses to delete its file, so
     * that it can never be restored, and retention tries again later. Its
     * message keeps the reason of the failed run and adds the refusal once.
     */
    public function deleteFile(): void
    {
        $failedRun = $this->status === BackupFileStatus::FAILED;

        try {
            $storage = $this->backup->storage->provider()->ssh($this->backup->server);
            $storage->delete($this->path());
        } catch (Throwable $e) {
            if (! $failedRun || ! $e instanceof StorageFileNotFound) {
                $prefix = __('Your storage could not delete the file of this run:');
                $alreadyReported = $failedRun && str_contains((string) $this->message, $prefix);
                $this->status = $failedRun ? BackupFileStatus::FAILED : BackupFileStatus::DELETE_FAILED;
                $this->message = $failedRun
                    ? ltrim(rtrim(Str::before((string) $this->message, $prefix))."\n".$prefix.' '.Str::limit($e->getMessage(), 1000))
                    : Str::limit($e->getMessage(), 1000);
                $this->save();

                if (! $alreadyReported) {
                    Notifier::send($this->backup->server, new FailedToDeleteBackupFileFromProvider($this));
                }

                return;
            }
        }

        $this->delete();
    }

    public static function extensionFor(BackupType $type): string
    {
        return $type === BackupType::DATABASE ? '.sql.gz' : '.tar.gz';
    }

    private function getBackupExtension(): string
    {
        if ($this->backup->type === BackupType::DATABASE
            && ($this->database_engine ?? $this->backup->database?->service?->name) === Clickhouse::id()) {
            return '.tar.gz';
        }

        return static::extensionFor($this->backup->type);
    }
}
