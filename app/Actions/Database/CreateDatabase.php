<?php

namespace App\Actions\Database;

use App\Actions\EnvironmentAttachment\ValidateEnvironmentResource;
use App\Enums\DatabaseStatus;
use App\Enums\DatabaseUserPermission;
use App\Enums\ServiceStatus;
use App\Models\Database;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateDatabase
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Server $server, array $input, bool $defer = false): Database
    {
        if ($defer) {
            Validator::make($input, array_fill_keys(['user', 'existing_user_id', 'username', 'password'], ['prohibited']))->validate();
        }
        $service = $this->resolveService($server, $input);
        /** @var \App\Services\Database\Database $handler */
        $handler = $service->handler();
        $this->validate($server, $service, $handler, $input);

        $existingUser = ! empty($input['user']) && ! empty($input['existing_user_id'])
            ? $server->databaseUsers()->findOrFail($input['existing_user_id'])
            : null;
        if ($existingUser) {
            app(ValidateEnvironmentResource::class)->databaseUser($existingUser, field: 'existing_user_id');
        }
        $newUser = ! $existingUser && ! empty($input['username']) ? [
            'service_id' => $service->id,
            'username' => $input['username'],
            'password' => $input['password'] ?? null,
            'permission' => DatabaseUserPermission::ADMIN->value,
        ] : null;
        if ($newUser) {
            app(CreateDatabaseUser::class)->validate($server, $service, $newUser);
        }

        $database = new Database([
            'server_id' => $server->id,
            'service_id' => $service->id,
            'charset' => $handler->usesCharsets() ? $input['charset'] : null,
            'collation' => $handler->usesCharsets() ? $input['collation'] : null,
            'name' => $input['name'],
        ]);

        if ($defer) {
            $database->status = DatabaseStatus::CREATING;
            $database->save();

            return $database;
        }
        $this->provision($database);

        if ($existingUser) {
            $existingUser->refresh();
            if ($existingUser->service_id !== $service->id) {
                throw ValidationException::withMessages([
                    'existing_user_id' => __('The database was created, but the access of this user has just changed. Link the user to the database yourself.'),
                ]);
            }
            if ($existingUser->environment_attachment_id !== null) {
                throw ValidationException::withMessages([
                    'existing_user_id' => __('The database was created, but this user is now managed by an environment resource. Detach the resource to link the user to the database.'),
                ]);
            }
            $existingUser->databases = array_values(array_unique([...$existingUser->databases ?? [], $database->name]));
            $existingUser->save();
            $handler->link($existingUser->username, $existingUser->host, [$database->name], $existingUser->permission->value);
        } elseif ($newUser) {
            app(CreateDatabaseUser::class)->create($server, $newUser, [$database->name]);
        }

        return $database;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function resolveService(Server $server, array $input): Service
    {
        Validator::make($input, [
            'service_id' => [
                'nullable',
                'integer',
                Rule::exists('services', 'id')
                    ->where('server_id', $server->id)
                    ->where('type', 'database')
                    ->where('status', ServiceStatus::READY->value),
            ],
        ])->validate();

        /** @var ?Service $service */
        $service = $server->databaseServices()->find($input['service_id'] ?? null) ?? $server->database();
        if (! $service) {
            throw ValidationException::withMessages([
                'service_id' => __('There is no database service on this server.'),
            ]);
        }
        if ($service->status !== ServiceStatus::READY) {
            throw ValidationException::withMessages([
                'service_id' => __('The database service is not ready.'),
            ]);
        }

        return $service;
    }

    /**
     * @throws ValidationException
     */
    public function provision(Database $database): void
    {
        $service = $database->service;
        if (! $service) {
            throw ValidationException::withMessages([
                'service_id' => __('The database service of this database is no longer installed.'),
            ]);
        }
        /** @var \App\Services\Database\Database $handler */
        $handler = $service->handler();
        $handler->create($database->name, $database->charset ?? '', $database->collation ?? '');
        $database->status = DatabaseStatus::READY;
        $database->save();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(Server $server, Service $service, \App\Services\Database\Database $handler, array $input): void
    {
        $rules = [
            'name' => [
                'required',
                'alpha_dash',
                Rule::notIn($handler->reservedNames()),
                Rule::unique('databases', 'name')->where('server_id', $server->id)->whereNull('deleted_at'),
            ],
            'username' => [
                'nullable',
                'alpha_dash',
                Rule::unique('database_users', 'username')->where('server_id', $server->id)->whereNull('deleted_at'),
            ],
            'password' => [
                'nullable',
                'string',
            ],
        ];
        if ($handler->usesCharsets()) {
            $rules['charset'] = [
                'required',
                'string',
                'regex:/^[A-Za-z0-9_]+$/',
            ];
            $rules['collation'] = [
                'required',
                'string',
                'regex:/^[A-Za-z0-9._@-]+$/',
            ];
        }
        if (isset($input['user']) && $input['user']) {
            $rules['existing_user_id'] = [
                'required',
                'integer',
                Rule::exists('database_users', 'id')->where('server_id', $server->id)->where('service_id', $service->id),
            ];
        }

        Validator::make($input, $rules)->validate();
    }
}
