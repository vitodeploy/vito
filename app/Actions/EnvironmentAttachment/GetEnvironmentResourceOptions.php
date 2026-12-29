<?php

namespace App\Actions\EnvironmentAttachment;

use App\Enums\ComponentType;
use App\Enums\DatabaseStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Models\Environment;
use App\Models\Service;
use App\Services\Database\Database;

class GetEnvironmentResourceOptions
{
    /** @return array<string, mixed> */
    public function get(Environment $environment): array
    {
        $services = Service::query()->whereHas('server', fn ($query) => $query->where('project_id', $environment->application->project_id)->where('status', ServerStatus::READY))
            ->whereIn('name', ['mysql', 'mariadb', 'postgresql', 'redis', 'valkey'])->where('status', ServiceStatus::READY)
            ->with(['server.databases:id,server_id,name', 'databases' => fn ($query) => $query->where('status', DatabaseStatus::READY)])->get();

        return ['component_server_ids' => $environment->components()->where('type', ComponentType::APP)->distinct()->pluck('server_id')->all(), 'services' => $services->map(fn (Service $service): array => [
            'id' => $service->id, 'name' => $service->name, 'type' => $service->type,
            'server_id' => $service->server_id, 'server_name' => $service->server->name,
            'databases' => $service->type === 'database' ? $service->databases->map(fn ($database): array => ['id' => $database->id, 'name' => $database->name])->all() : [],
            'taken_names' => $service->type === 'database' ? $service->server->databases->pluck('name')->values()->all() : [],
            ...$this->charsets($service),
        ])->all()];
    }

    /** @return array{charsets: array<string, array{default: ?string, list: array<string>}>, default_charset: string} */
    private function charsets(Service $service): array
    {
        $handler = $service->handler();
        if (! $handler instanceof Database) {
            return ['charsets' => [], 'default_charset' => ''];
        }

        $charsets = [];
        foreach ($service->type_data['charsets'] ?? [] as $charset => $collations) {
            $charsets[$charset] = [...$collations, 'default' => $handler->defaultCollation($charset)];
        }

        return ['charsets' => $charsets, 'default_charset' => $handler->defaultCharset()];
    }
}
