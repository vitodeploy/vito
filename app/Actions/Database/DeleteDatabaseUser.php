<?php

namespace App\Actions\Database;

use App\Actions\EnvironmentAttachment\ValidateEnvironmentResource;
use App\Models\DatabaseUser;
use App\Models\EnvironmentAttachment;
use App\Models\Server;
use App\Services\Database\Database;
use Illuminate\Validation\ValidationException;

class DeleteDatabaseUser
{
    public function delete(Server $server, DatabaseUser $databaseUser, ?EnvironmentAttachment $attachment = null): void
    {
        app(ValidateEnvironmentResource::class)->databaseUser($databaseUser, $attachment);

        $service = $databaseUser->service ?? throw ValidationException::withMessages([
            'database_user' => __('The database service of this database user is no longer installed.'),
        ]);
        /** @var Database $handler */
        $handler = $service->handler();
        $handler->deleteUser($databaseUser->username, $databaseUser->host);
        $databaseUser->delete();
    }
}
