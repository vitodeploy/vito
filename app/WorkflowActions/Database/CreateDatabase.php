<?php

namespace App\WorkflowActions\Database;

use App\DTOs\DynamicField;
use App\Models\Database;
use App\Models\Server;
use App\Services\Database\Database as DatabaseHandler;
use App\WorkflowActions\AbstractWorkflowAction;

class CreateDatabase extends AbstractWorkflowAction
{
    public function inputs(): array
    {
        return [
            DynamicField::make('server_id')->resource('server')->label('Server'),
            DynamicField::make('database_service_id')->resource('database_service', 'server_id')->label('Database Service')->description('Optional. Defaults to the first installed database service on the server'),
            DynamicField::make('name')->text()->label('Database Name'),
            DynamicField::make('charset')->text()->label('Charset')->description("Optional. Defaults to the service's default")->half(),
            DynamicField::make('collation')->text()->label('Collation')->description("Optional. Defaults to the service's default")->half(),
            DynamicField::make('username')->text()->label('Username')->description('Optional, creates a database user with access to this database'),
            DynamicField::make('password')->passwordWithToggle()->label('Password'),
        ];
    }

    public function outputs(): array
    {
        return [
            'server_id' => 'The ID of the server where the database was created',
            'used_database_service_id' => 'The ID of the database service used',
            'database_name' => 'The name of the created database',
            'database_id' => 'The ID of the created database',
            'database_user_id' => 'The ID of the created database user (if a user was created)',
            'database_user_username' => 'The name of the created database user (if a user was created)',
        ];
    }

    public function run(array $input): array
    {
        /** @var Server $server */
        $server = Server::query()->findOrFail($input['server_id']);

        $this->authorize('create', [Database::class, $server]);

        unset($input['service_id']);
        if (! empty($input['database_service_id'])) {
            $input['service_id'] = $input['database_service_id'];
        }

        if (empty($input['charset']) || empty($input['collation'])) {
            $service = $server->databaseServices()->find($input['service_id'] ?? null) ?? $server->database();
            $charsets = $service?->type_data['charsets'] ?? [];
            if (empty($input['charset'])) {
                $handler = $service?->handler();
                $input['charset'] = $handler instanceof DatabaseHandler ? $handler->defaultCharset() : '';
            }
            if (empty($input['collation'])) {
                $collations = $charsets[$input['charset']] ?? [];
                $input['collation'] = $collations['default'] ?? ($collations['list'][0] ?? '');
            }
        }

        $database = app(\App\Actions\Database\CreateDatabase::class)->create($server, $input);

        $outputs = [
            'server_id' => $server->id,
            'used_database_service_id' => $database->service_id,
            'database_name' => $database->name,
            'database_id' => $database->id,
        ];
        if (isset($input['username']) && $input['username']) {
            $databaseUser = $server->databaseUsers()->where('username', $input['username'])->first();
            if ($databaseUser) {
                $outputs['database_user_id'] = $databaseUser->id;
                $outputs['database_user_username'] = $databaseUser->username;
            }
        }

        return $outputs;
    }
}
