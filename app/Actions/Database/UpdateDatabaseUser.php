<?php

namespace App\Actions\Database;

use App\Actions\EnvironmentAttachment\ValidateEnvironmentResource;
use App\Enums\DatabaseUserPermission;
use App\Exceptions\SSHError;
use App\Models\DatabaseUser;
use App\Models\Service;
use App\Services\Database\Database;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateDatabaseUser
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(DatabaseUser $databaseUser, array $input): DatabaseUser
    {
        try {
            return Cache::lock('unique-queue:server-'.$databaseUser->server_id, 600)
                ->block(10, fn (): DatabaseUser => $this->apply($databaseUser, $input));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['permission' => 'Another operation on this server is in progress. Please retry.']);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function apply(DatabaseUser $databaseUser, array $input): DatabaseUser
    {
        app(ValidateEnvironmentResource::class)->databaseUser($databaseUser);
        $service = $databaseUser->service ?? throw ValidationException::withMessages([
            'database_user' => __('The database service of this database user is no longer installed.'),
        ]);
        $access = $databaseUser->only(['service_id', 'host', 'permission', 'databases']);
        $this->validate($databaseUser, $service, $input);
        if ($databaseUser->refresh()->only(['service_id', 'host', 'permission', 'databases']) !== $access) {
            throw ValidationException::withMessages([
                'permission' => __('The access of this user has just changed. Try again.'),
            ]);
        }

        $oldHost = $databaseUser->host;
        $oldPermission = $databaseUser->permission;
        $newPassword = $input['password'] ?? null;
        $newHost = $this->changedHost($databaseUser, $input);
        $permissionChanged = false;

        if ($newHost !== null) {
            $databaseUser->host = $newHost;
        }

        if ($newPassword) {
            $databaseUser->password = $newPassword;
        }

        if ($input['permission'] !== $oldPermission->value) {
            $databaseUser->permission = $input['permission'];
            $permissionChanged = true;
        }

        if ($newPassword || $newHost) {
            /** @var Database $databaseHandler */
            $databaseHandler = $service->handler();
            $databaseHandler->updateUser(
                $databaseUser->username,
                $oldHost,
                $newPassword,
                $newHost
            );
        }

        $databaseUser->save();

        if ($newHost || $permissionChanged) {
            try {
                $this->updatePermissions($databaseUser, $service, $oldHost, $newHost);
            } catch (SSHError $e) {
                $databaseUser->permission = $oldPermission;
                $databaseUser->save();

                throw $e;
            }
        }

        return $databaseUser;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(DatabaseUser $databaseUser, Service $service, array $input): void
    {
        $rules = [];

        if (isset($input['password'])) {
            $rules['password'] = [
                'required',
                'min:6',
                'not_regex:/[\x00-\x1F\x7F]/',
            ];
        }

        /** @var Database $handler */
        $handler = $service->handler();

        if ($handler->usesHost()) {
            $rules['host'] = [
                isset($input['remote']) && $input['remote'] ? 'required' : 'nullable',
                'regex:/^[A-Za-z0-9%._:\-]*$/',
            ];
        }

        $rules['permission'] = [
            'required',
            Rule::in(array_map(fn ($case) => $case->value, DatabaseUserPermission::cases())),
        ];

        Validator::make($input, $rules)->validate();

        $newHost = $this->changedHost($databaseUser, $input);
        if ($newHost !== null && $handler->databaseUserExists($databaseUser->server, $databaseUser->username, $newHost, $databaseUser)) {
            throw ValidationException::withMessages([
                'host' => __('A database user with this username and host already exists.'),
            ]);
        }

        if ($handler->usesHost() && ($newHost !== null || $input['permission'] !== $databaseUser->permission->value)) {
            app(ValidateKnownDatabases::class)->validate($service, $databaseUser->databases ?? [], 'permission');
            app(ValidateGrantDatabases::class)->validate($service, $databaseUser->databases ?? [], 'permission');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function changedHost(DatabaseUser $databaseUser, array $input): ?string
    {
        if (! isset($input['remote'])) {
            return null;
        }

        $handler = $databaseUser->service?->handler();
        if (! $handler instanceof Database || ! $handler->usesHost()) {
            return null;
        }

        $resolved = $input['remote'] ? (! empty($input['host']) ? $input['host'] : '%') : 'localhost';

        return $resolved !== $databaseUser->host ? $resolved : null;
    }

    private function updatePermissions(DatabaseUser $databaseUser, Service $service, string $oldHost, ?string $newHost): void
    {
        /** @var Database $databaseHandler */
        $databaseHandler = $service->handler();

        if (count($databaseUser->databases) === 0) {
            if ($databaseHandler->hasUnlistedGrants()) {
                $databaseHandler->unlink($databaseUser->username, $oldHost);
            }

            return;
        }

        $databaseHandler->unlink($databaseUser->username, $oldHost);

        $databaseHandler->link(
            $databaseUser->username,
            $newHost ?? $databaseUser->host,
            $databaseUser->databases,
            $databaseUser->permission->value
        );
    }
}
