<?php

namespace App\Actions\Database;

use App\Enums\DatabaseStatus;
use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Service;
use App\Services\Database\Database;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SyncDatabases
{
    public function sync(Server $server, ?Service $only = null): void
    {
        $services = $this->services($server, $only);
        if ($services->isEmpty()) {
            return;
        }

        $rows = [];
        foreach ($services as $service) {
            /** @var Database $handler */
            $handler = $service->handler();
            $this->updateCharsets($service, $handler);
            foreach ($handler->getDatabases() as $database) {
                $rows[$service->id][$database[0]] = $database;
            }
        }

        $live = array_map(fn (array $databases): array => array_keys($databases), $rows);
        $live += array_fill_keys($services->modelKeys(), []);
        $decisions = $this->assign($server, $live);
        $complete = $server->databaseServices()->count() === $services->count();

        DB::transaction(function () use ($server, $services, $rows, $decisions, $complete): void {
            $this->applyOwnership($server, 'databases', $decisions);
            foreach ($services as $service) {
                $assigned = $this->assignedNames($decisions, $service->id);
                $this->syncService($service, array_intersect_key($rows[$service->id] ?? [], array_flip($assigned)), $complete);
            }
        });
    }

    /**
     * @param  array<string, array<int, ?string>>  $databases
     */
    public function syncService(Service $service, array $databases, bool $complete = true): void
    {
        foreach ($databases as $database) {
            /** @var ?\App\Models\Database $db */
            $db = $service->databases()
                ->where('name', $database[0])
                ->first();

            if ($db === null) {
                $service->databases()->create([
                    'server_id' => $service->server_id,
                    'name' => $database[0],
                    'collation' => $database[2],
                    'charset' => $database[1],
                    'status' => DatabaseStatus::READY,
                ]);

                continue;
            }

            if ($db->collation !== $database[2] || $db->charset !== $database[1]) {
                $db->update([
                    'collation' => $database[2],
                    'charset' => $database[1],
                ]);
            }
        }

        if ($complete) {
            $this->clearNeedsSync($service, 'databases');
        }
    }

    /**
     * @param  array<int, array<int, string>>  $live
     * @return array<int, array{type: 'create'|'update'|'reassign'|'adopt'|'skip', name: string, service_id: int, owner_id: ?int}>
     */
    public function assign(Server $server, array $live): array
    {
        /** @var array<string, ?int> $owners */
        $owners = $server->databases()->orderBy('id')->pluck('service_id', 'name')->all();

        return $this->decide($owners, $live, $this->flaggedServiceIds($server, 'databases'));
    }

    /**
     * @param  array<string, ?int>  $owners
     * @param  array<int, array<int, string>>  $live
     * @param  array<int, int>  $flagged
     * @return array<int, array{type: 'create'|'update'|'reassign'|'adopt'|'skip', name: string, service_id: int, owner_id: ?int}>
     */
    public function decide(array $owners, array $live, array $flagged = []): array
    {
        $liveOn = [];
        foreach ($live as $serviceId => $names) {
            foreach (array_unique($names) as $name) {
                $liveOn[$name][] = $serviceId;
            }
        }

        $decisions = [];
        foreach ($liveOn as $name => $serviceIds) {
            $name = (string) $name;
            $hasRow = array_key_exists($name, $owners);
            $owner = $hasRow ? $owners[$name] : null;

            $winner = match (true) {
                ! $hasRow, $owner === null => $serviceIds[0],
                ! array_key_exists($owner, $live) => null,
                in_array($owner, $serviceIds, true) => $owner,
                in_array($owner, $flagged, true) => $serviceIds[0],
                default => array_values(array_intersect($serviceIds, $flagged))[0] ?? null,
            };

            $type = match (true) {
                ! $hasRow => 'create',
                $owner === null => 'adopt',
                $winner === $owner => 'update',
                default => 'reassign',
            };

            foreach ($serviceIds as $serviceId) {
                $decisions[] = [
                    'type' => $serviceId === $winner ? $type : 'skip',
                    'name' => $name,
                    'service_id' => $serviceId,
                    'owner_id' => $owner,
                ];
            }
        }

        return $decisions;
    }

    /**
     * @param  'databases'|'databaseUsers'  $relation
     * @param  array<int, array{type: string, name: string, service_id: int, owner_id: ?int}>  $decisions
     */
    public function applyOwnership(Server $server, string $relation, array $decisions): void
    {
        $column = $relation === 'databases' ? 'name' : 'username';

        foreach ($decisions as $decision) {
            if ($decision['type'] === 'reassign' || $decision['type'] === 'adopt') {
                $server->{$relation}()
                    ->where($column, $decision['name'])
                    ->where(fn ($query) => $decision['owner_id'] === null
                        ? $query->whereNull('service_id')
                        : $query->where('service_id', $decision['owner_id']))
                    ->update(['service_id' => $decision['service_id']]);
            }

            if ($decision['type'] === 'skip') {
                ServerLog::log($server, 'sync-database-name-conflict', __('":name" exists on more than one database service. Vito keeps it on its current service and skipped it on service #:service.', [
                    'name' => $decision['name'],
                    'service' => $decision['service_id'],
                ]));
            }
        }
    }

    /**
     * @param  array<int, array{type: string, name: string, service_id: int, owner_id: ?int}>  $decisions
     * @return array<int, string>
     */
    public function assignedNames(array $decisions, int $serviceId): array
    {
        return array_values(array_map(
            fn (array $decision): string => $decision['name'],
            array_filter($decisions, fn (array $decision): bool => $decision['service_id'] === $serviceId && $decision['type'] !== 'skip'),
        ));
    }

    /**
     * @return Collection<int, Service>
     */
    public function services(Server $server, ?Service $only = null): Collection
    {
        if ($only) {
            return new Collection([$only]);
        }

        return $server->databaseServices()->where('status', ServiceStatus::READY)->orderBy('id')->get();
    }

    /**
     * @return array<int, int>
     */
    public function flaggedServiceIds(Server $server, string $entry): array
    {
        return $server->databaseServices()->get()
            ->filter(fn (Service $service): bool => in_array($entry, (array) ($service->type_data['needs_sync'] ?? []), true))
            ->modelKeys();
    }

    public function clearNeedsSync(Service $service, string $entry): void
    {
        $this->updateTypeData($service, function (array $typeData) use ($entry): array {
            if (! is_array($typeData['needs_sync'] ?? null)) {
                return $typeData;
            }

            $pending = array_values(array_diff($typeData['needs_sync'], [$entry]));
            if ($pending === []) {
                unset($typeData['needs_sync']);
            } else {
                $typeData['needs_sync'] = $pending;
            }

            return $typeData;
        });
    }

    private function updateCharsets(Service $service, Database $handler): void
    {
        $charsets = $handler->getCharsets();

        $this->updateTypeData($service, fn (array $typeData): array => [
            ...$typeData,
            'charsets' => $charsets['charsets'] ?? [],
            'defaultCharset' => $charsets['defaultCharset'] ?? '',
        ]);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function updateTypeData(Service $service, callable $change): void
    {
        DB::transaction(function () use ($service, $change): void {
            $fresh = Service::query()->lockForUpdate()->findOrFail($service->id);
            $fresh->type_data = $change($fresh->type_data ?? []);
            $fresh->save();
        });
        $service->refresh();
    }
}
