<?php

namespace App\Actions\Backup;

use App\DTOs\SocketEventDTO;
use App\Enums\BackupFileStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseStatus;
use App\Events\SocketEvent;
use App\Http\Resources\BackupFileResource;
use App\Jobs\Backup\RestoreDatabaseJob;
use App\Jobs\Backup\RestoreFileJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Database;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class RestoreBackup
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function restore(BackupFile $backupFile, array $input): void
    {
        $this->validate($backupFile, $input, $backupFile->backup->type);
        $previous = $this->claim($backupFile);

        $backup = $backupFile->backup;
        $backupFile->message = null;

        try {
            if ($backup->type === BackupType::DATABASE) {
                $this->restoreDatabase($backupFile, $input);
            }

            if ($backup->type === BackupType::FILE) {
                $this->restoreFile($backupFile, $input);
            }
        } catch (Throwable $e) {
            BackupFile::query()
                ->whereKey($backupFile->id)
                ->where('status', BackupFileStatus::RESTORING)
                ->update($previous);
            $this->broadcastFileUpdate($backupFile->refresh());

            throw $e;
        }

        app(BroadcastBackupUpdate::class)->broadcast($backup);
    }

    /**
     * Claims the file in one query, so neither retention nor a deletion of the
     * backup can delete it during the restore, and a failed run can't become a
     * usable backup. The claim leaves the message and target as they were, so
     * reading them afterwards gives what belongs to the previous status.
     *
     * @return array{status: ?BackupFileStatus, message: ?string, restored_to: ?string}
     *
     * @throws ValidationException
     */
    private function claim(BackupFile $backupFile): array
    {
        $previous = DB::transaction(function () use ($backupFile): ?array {
            Backup::query()->whereKey($backupFile->backup_id)->lockForUpdate()->first();
            $status = $backupFile->fresh()?->status;

            $claimed = BackupFile::query()
                ->whereKey($backupFile->id)
                ->where('status', $status)
                ->whereIn('status', [
                    BackupFileStatus::CREATED,
                    BackupFileStatus::RESTORED,
                    BackupFileStatus::RESTORE_FAILED,
                    BackupFileStatus::DELETE_FAILED,
                ])
                ->whereNotIn('backup_id', Backup::query()->select('id')->beingDeleted())
                ->update(['status' => BackupFileStatus::RESTORING]);

            if ($claimed === 0) {
                return null;
            }

            $backupFile->refresh();

            return [
                'status' => $status,
                'message' => $backupFile->message,
                'restored_to' => $backupFile->restored_to,
            ];
        });

        if ($previous === null) {
            $field = $backupFile->backup->type === BackupType::DATABASE ? 'database' : 'path';

            throw ValidationException::withMessages([
                $field => __('This backup file is not available for restore.'),
            ]);
        }

        return $previous;
    }

    private function restoreDatabase(BackupFile $backupFile, array $input): void
    {
        /** @var Database $database */
        $database = Database::query()->with('server')->findOrFail($input['database']);
        $backupFile->restored_to = $database->server_id === $backupFile->backup->server_id
            ? $database->name
            : "{$database->name} ({$database->server->name})";
        $backupFile->save();
        $this->broadcastFileUpdate($backupFile);

        dispatch(new RestoreDatabaseJob($backupFile, $database))->onQueue('ssh');
    }

    private function restoreFile(BackupFile $backupFile, array $input): void
    {
        $restorePath = $input['path'];
        $owner = $input['owner'];
        $permissions = $input['permissions'] ?? '755';

        $backupFile->restored_to = $restorePath;
        $backupFile->save();
        $this->broadcastFileUpdate($backupFile);

        dispatch(new RestoreFileJob($backupFile, $restorePath, $owner, $permissions))->onQueue('ssh');
    }

    private function broadcastFileUpdate(BackupFile $backupFile): void
    {
        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $backupFile->backup->server->project_id,
            type: 'backup-file.updated',
            data: new BackupFileResource($backupFile),
        ));
    }

    private function validate(BackupFile $backupFile, array $input, BackupType $backupType): void
    {
        $rules = [];

        if ($backupType === BackupType::DATABASE) {
            $rules['database'] = [
                'bail',
                'required',
                Rule::exists('databases', 'id')
                    ->whereNull('deleted_at')
                    ->whereIn('server_id', $backupFile->backup->server->project->servers()->pluck('id')->all()),
                function (string $attribute, mixed $value, Closure $fail) use ($backupFile): void {
                    /** @var ?Database $database */
                    $database = Database::query()->with('server')->find($value);
                    if (! $database) {
                        return;
                    }

                    if ($database->server->project_id !== $backupFile->backup->server->project_id) {
                        $fail('The selected database does not belong to this project.');

                        return;
                    }

                    if (! $database->server->isReady()) {
                        $fail('The selected server is not ready.');

                        return;
                    }

                    if ($database->status !== DatabaseStatus::READY) {
                        $fail('The selected database is not ready.');

                        return;
                    }

                    $error = $backupFile->restoreCompatibilityError($database);
                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ];
        } else {
            $rules['path'] = [
                'required',
                'string',
                'regex:/^\/[^\r\n]*$/',
            ];
            $rules['owner'] = [
                'required',
                'string',
                'regex:/^[a-zA-Z0-9_-]+(:[a-zA-Z0-9_-]+)?$/',
            ];
            $rules['permissions'] = [
                'required',
                'string',
                'regex:/^[0-7]{3,4}$/',
            ];
        }

        Validator::make($input, $rules)->validate();
    }
}
