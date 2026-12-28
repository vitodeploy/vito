<?php

namespace App\Actions\Database;

use App\Enums\DatabaseStatus;
use App\Enums\DatabaseUserPermission;
use App\Models\Database;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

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
        $this->validate($server, $input);

        $existingUser = ! empty($input['user']) && ! empty($input['existing_user_id'])
            ? $server->databaseUsers()->findOrFail($input['existing_user_id'])
            : null;
        if ($existingUser) {
            app(ValidateGrantDatabases::class)->validate($server, $existingUser->databases ?? [], 'existing_user_id');
        }

        $database = new Database([
            'server_id' => $server->id,
            'charset' => $input['charset'],
            'collation' => $input['collation'],
            'name' => $input['name'],
        ]);

        if ($defer) {
            $database->status = DatabaseStatus::CREATING;
            $database->save();

            return $database;
        }
        $this->provision($database);

        $hasCreatedUser = false;
        if ($existingUser) {
            $databases = $existingUser->refresh()->databases ?? [];
            $databases[] = $database->name;
            app(LinkUser::class)->link($existingUser, ['databases' => $databases], checked: true);
            $hasCreatedUser = true;
        }

        if (! $hasCreatedUser && (isset($input['username']) && $input['username'])) {
            app(CreateDatabaseUser::class)->create($server, [
                'username' => $input['username'],
                'password' => $input['password'],
                'permission' => DatabaseUserPermission::ADMIN->value,
            ], [$database->name]);
        }

        return $database;
    }

    public function provision(Database $database): void
    {
        /** @var Service $service */
        $service = $database->server->database();
        /** @var \App\Services\Database\Database $handler */
        $handler = $service->handler();
        $handler->create($database->name, $database->charset, $database->collation);
        $database->status = DatabaseStatus::READY;
        $database->save();
    }

    private function validate(Server $server, array $input): void
    {
        $rules = [
            'name' => [
                'required',
                'alpha_dash',
                Rule::unique('databases', 'name')->where('server_id', $server->id)->whereNull('deleted_at'),
            ],
            'charset' => [
                'required',
                'string',
                'regex:/^[A-Za-z0-9_]+$/',
            ],
            'collation' => [
                'required',
                'string',
                'regex:/^[A-Za-z0-9._@-]+$/',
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
        if (isset($input['user']) && $input['user']) {
            $rules['existing_user_id'] = [
                'required',
                'integer',
                Rule::exists('database_users', 'id')->where('server_id', $server->id),
            ];
        }

        Validator::make($input, $rules)->validate();
    }
}
