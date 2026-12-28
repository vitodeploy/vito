<?php

namespace App\Actions\Backup;

use App\Enums\BackupFileStatus;
use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseStatus;
use App\Jobs\Backup\DeleteJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Server;
use App\Models\StorageProvider;
use App\Models\User;
use App\ValidationRules\CronRule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManageBackup
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function create(Server $server, array $input, User $actor): Backup
    {
        $this->validate($server, $input, $actor);

        Gate::forUser($actor)->authorize('view', StorageProvider::query()->findOrFail($input['storage']));

        $backupType = BackupType::from($input['type'] ?? BackupType::DATABASE->value);

        $backup = new Backup([
            'type' => $backupType,
            'server_id' => $server->id,
            'database_id' => $backupType === BackupType::DATABASE ? $input['database'] : null,
            'path' => $backupType === BackupType::FILE ? $input['path'] : null,
            'prefix' => $this->normalizePrefix($input['prefix'] ?? null),
            'storage_id' => $input['storage'],
            'interval' => $input['interval'] == 'custom' ? $input['custom_interval'] : $input['interval'],
            'keep_backups' => $input['keep'],
        ]);
        $backup->enabled = true;
        $backup->save();

        app(RunBackup::class)->run($backup);

        return $backup;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(Backup $backup, array $input): void
    {
        Validator::make($input, [
            ...self::scheduleRules($input),
            'prefix' => self::prefixRules(),
        ])->validate();

        if (array_key_exists('prefix', $input)) {
            $backup->prefix = $this->normalizePrefix($input['prefix']);
        }
        $backup->interval = $input['interval'] == 'custom' ? $input['custom_interval'] : $input['interval'];
        $backup->keep_backups = $input['keep'];
        $backup->save();
    }

    /**
     * Marks the backup only when none of its files is being restored. The row
     * lock is shared with RestoreBackup, so that no restore can start in between.
     *
     * @throws ValidationException
     */
    public function delete(Backup $backup): void
    {
        $claimed = DB::transaction(function () use ($backup): int {
            Backup::query()->whereKey($backup->id)->lockForUpdate()->first();

            return Backup::query()
                ->whereKey($backup->id)
                ->where(fn (Builder $query) => $query
                    ->whereNull('status')
                    ->orWhere('updated_at', '<', BackupFile::staleBefore()))
                ->whereDoesntHave('files', fn (Builder $query) => $query
                    ->where('status', BackupFileStatus::RESTORING)
                    ->where('updated_at', '>=', BackupFile::staleBefore()))
                ->update(['status' => BackupStatus::DELETING]);
        });

        if ($claimed === 0) {
            throw ValidationException::withMessages([
                'backup' => __('This backup cannot be deleted now, because it is already being deleted or one of its files is being restored.'),
            ]);
        }

        $backup->refresh();

        try {
            app(BroadcastBackupUpdate::class)->broadcast($backup);

            dispatch(new DeleteJob($backup))->onQueue('ssh');
        } catch (Throwable $e) {
            Backup::query()->whereKey($backup->id)->update(['status' => null]);
            app(BroadcastBackupUpdate::class)->broadcast($backup);

            throw $e;
        }
    }

    public function enable(Backup $backup): void
    {
        if ($backup->status === BackupStatus::DELETING) {
            throw ValidationException::withMessages([
                'backup' => __('This backup is being deleted and cannot be enabled.'),
            ]);
        }

        $backup->enabled = true;
        $backup->save();

        app(BroadcastBackupUpdate::class)->broadcast($backup);
    }

    public function stop(Backup $backup): void
    {
        $backup->enabled = false;
        $backup->save();

        app(BroadcastBackupUpdate::class)->broadcast($backup);
    }

    private function validate(Server $server, array $input, User $actor): void
    {
        $backupType = BackupType::from($input['type'] ?? BackupType::DATABASE->value);

        $rules = [
            'type' => [
                'required',
                Rule::in([BackupType::DATABASE->value, BackupType::FILE->value]),
            ],
            'storage' => [
                'required',
                Rule::exists('storage_providers', 'id')
                    ->where('user_id', $actor->id)
                    ->where(fn ($query) => $query->where('project_id', $server->project_id)->orWhereNull('project_id')),
            ],
            ...self::scheduleRules($input),
            'prefix' => self::prefixRules(),
        ];

        if ($backupType === BackupType::DATABASE) {
            $rules['database'] = [
                'required',
                Rule::exists('databases', 'id')
                    ->where('server_id', $server->id)
                    ->where('status', DatabaseStatus::READY),
            ];
        } else {
            $rules['path'] = [
                'required',
                'string',
                'min:1',
            ];
        }

        Validator::make($input, $rules)->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, mixed>>
     */
    private static function scheduleRules(array $input): array
    {
        $rules = [
            'keep' => [
                'required',
                'integer',
                'min:1',
            ],
            'interval' => [
                'required',
                Rule::in(array_keys(config('core.cronjob_intervals'))),
            ],
        ];

        if (($input['interval'] ?? null) === 'custom') {
            $rules['custom_interval'] = [
                'bail',
                'required',
                'string',
                new CronRule,
            ];
        }

        return $rules;
    }

    /**
     * @return array<int, string>
     */
    private static function prefixRules(): array
    {
        return [
            'nullable',
            'alpha_dash:ascii',
            'max:50',
        ];
    }

    /**
     * Prefixes are lowercased so two backups can't map to the same file on
     * case-insensitive storage such as Dropbox.
     */
    private function normalizePrefix(string|int|float|null $prefix): ?string
    {
        $prefix = strtolower(trim((string) $prefix));

        return $prefix === '' ? null : $prefix;
    }
}
