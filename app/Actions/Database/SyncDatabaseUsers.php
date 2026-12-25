<?php

namespace App\Actions\Database;

use App\Enums\DatabaseUserStatus;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Models\Service;
use App\Services\Database\Database;

class SyncDatabaseUsers
{
    public function sync(Server $server): void
    {
        $service = $server->database();
        if (! $service instanceof Service) {
            return;
        }
        /** @var Database $handler */
        $handler = $service->handler();

        $this->updateUsers($server, $handler);
    }

    private function updateUsers(Server $server, Database $handler): void
    {
        $users = $handler->getUsers();
        foreach ($users as $user) {
            $databases = in_array($user[2], ['', 'NULL'], true) ? [] : explode(',', $user[2]);

            $query = $server->databaseUsers()->where('username', $user[0]);

            if ($user[1] !== '') {
                $query->where('host', $user[1]);
            }

            /** @var ?DatabaseUser $databaseUser */
            $databaseUser = $query->first();

            if ($databaseUser === null) {
                $server->databaseUsers()->create([
                    'username' => $user[0],
                    'host' => $user[1],
                    'databases' => $databases,
                    'status' => DatabaseUserStatus::READY,
                ]);

                continue;
            }

            if ($databaseUser->environment_attachment_id === null) {
                $databaseUser->databases = $databases;
                $databaseUser->save();
            }
        }
    }
}
