<?php

namespace App\Models;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use Database\Factories\BackupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property BackupType $type
 * @property int $server_id
 * @property int $storage_id
 * @property int $database_id
 * @property string $path
 * @property ?string $prefix
 * @property string $interval
 * @property int $keep_backups
 * @property ?BackupStatus $status
 * @property bool $enabled
 * @property Server $server
 * @property StorageProvider $storage
 * @property ?Database $database
 * @property BackupFile[] $files
 */
class Backup extends AbstractModel
{
    /** @use HasFactory<BackupFactory> */
    use HasFactory;

    protected $fillable = [
        'type',
        'server_id',
        'storage_id',
        'database_id',
        'path',
        'prefix',
        'interval',
        'keep_backups',
        'status',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'storage_id' => 'integer',
        'database_id' => 'integer',
        'keep_backups' => 'integer',
        'type' => BackupType::class,
        'status' => BackupStatus::class,
        'enabled' => 'boolean',
    ];

    public static function boot(): void
    {
        parent::boot();

        static::deleting(function ($backup): void {
            /** @var Backup $backup */
            $backup->files()->each(function ($file): void {
                /** @var BackupFile $file */
                $file->delete();
            });
        });
    }

    /**
     * A deletion whose job can't be active any more doesn't block the backup.
     *
     * @param  Builder<Backup>  $query
     */
    public function scopeBeingDeleted(Builder $query): void
    {
        $query->where('status', BackupStatus::DELETING)->where('updated_at', '>=', BackupFile::staleBefore());
    }

    public function isBeingDeleted(): bool
    {
        return static::query()->whereKey($this->id)->beingDeleted()->exists();
    }

    public function isCustomInterval(): bool
    {
        $intervals = array_keys(config('core.cronjob_intervals'));
        $intervals = array_filter($intervals, fn ($interval): bool => $interval !== 'custom');

        return ! in_array($this->interval, $intervals);
    }

    /**
     * @return BelongsTo<Server, covariant $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<StorageProvider, covariant $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(StorageProvider::class, 'storage_id');
    }

    /**
     * @return BelongsTo<Database, covariant $this>
     */
    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class)->withTrashed();
    }

    /**
     * @return HasMany<BackupFile, covariant $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(BackupFile::class, 'backup_id');
    }

    /**
     * @return HasOne<BackupFile, covariant $this>
     */
    public function lastFile(): HasOne
    {
        return $this->hasOne(BackupFile::class, 'backup_id')->latest();
    }
}
