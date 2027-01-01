<?php

namespace App\Actions\Database;

use App\Enums\DatabaseUserPermission;
use App\Enums\DatabaseUserStatus;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Models\Service;
use App\Services\Database\Database;
use Illuminate\Support\Facades\DB;

class SyncDatabaseUsers
{
    public function sync(Server $server): void
    {
        $syncDatabases = app(SyncDatabases::class);
        $services = $syncDatabases->services($server);
        if ($services->isEmpty()) {
            return;
        }

        $rows = [];
        foreach ($services as $service) {
            /** @var Database $handler */
            $handler = $service->handler();
            $rows[$service->id] = $handler->getUsers();
        }

        $live = array_map(fn (array $users): array => array_column($users, 0), $rows);
        $decisions = $this->assign($server, $live);
        $complete = $server->databaseServices()->count() === $services->count();

        DB::transaction(function () use ($server, $services, $rows, $decisions, $complete, $syncDatabases): void {
            $syncDatabases->applyOwnership($server, 'databaseUsers', $decisions);
            foreach ($services as $service) {
                $assigned = $syncDatabases->assignedNames($decisions, $service->id);
                $users = array_filter($rows[$service->id], fn (array $user): bool => in_array((string) $user[0], $assigned, true));
                $this->syncService($service, $users, $complete);
            }
        });
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: array<int, string>, 3?: string}>  $users
     */
    public function syncService(Service $service, array $users, bool $complete = true): void
    {
        foreach ($users as $user) {
            $databases = in_array($user[2], [[''], ['NULL']], true) ? [] : $user[2];

            $query = $service->databaseUsers()->where('username', $user[0]);

            if ($user[1] !== '') {
                $query->where('host', $user[1]);
            }

            /** @var ?DatabaseUser $databaseUser */
            $databaseUser = $query->first();

            if ($databaseUser === null) {
                $service->databaseUsers()->create([
                    'server_id' => $service->server_id,
                    'username' => $user[0],
                    'host' => $user[1],
                    'databases' => $databases,
                    'permission' => DatabaseUserPermission::tryFrom($user[3] ?? '') ?? DatabaseUserPermission::ADMIN,
                    'status' => DatabaseUserStatus::READY,
                ]);

                continue;
            }

            if ($databaseUser->environment_attachment_id === null) {
                $live = DatabaseUserPermission::tryFrom($user[3] ?? '');
                $levels = array_column(DatabaseUserPermission::cases(), 'value');
                if ($live !== null && $databases !== [] && array_search($live->value, $levels, true) < array_search($databaseUser->permission->value, $levels, true)) {
                    $databaseUser->permission = $live;
                }
                $databaseUser->databases = $databases;
                $databaseUser->save();
            }
        }

        if ($complete) {
            app(SyncDatabases::class)->clearNeedsSync($service, 'users');
        }
    }

    /**
     * @param  array<int, array<int, string>>  $live
     * @return array<int, array{type: 'create'|'update'|'reassign'|'adopt'|'skip', name: string, service_id: int, owner_id: ?int}>
     */
    public function assign(Server $server, array $live): array
    {
        /** @var array<string, ?int> $owners */
        $owners = $server->databaseUsers()->orderByDesc('id')->pluck('service_id', 'username')->all();

        $syncDatabases = app(SyncDatabases::class);

        return $syncDatabases->decide($owners, $live, $syncDatabases->flaggedServiceIds($server, 'users'));
    }
}
