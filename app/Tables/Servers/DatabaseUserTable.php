<?php

namespace App\Tables\Servers;

use App\Models\DatabaseUser;
use App\Services\Database\Database;
use Forjed\InertiaTable\Column;
use Forjed\InertiaTable\Columns\ActionsColumn;
use Forjed\InertiaTable\Columns\ComponentColumn;
use Forjed\InertiaTable\Columns\DateTimeColumn;
use Forjed\InertiaTable\Columns\EnumColumn;
use Forjed\InertiaTable\Columns\TextColumn;
use Forjed\InertiaTable\Table;

class DatabaseUserTable extends Table
{
    protected bool $showHost = false;

    protected bool $showService = false;

    public function withHost(bool $showHost = true): static
    {
        $this->showHost = $showHost;

        return $this;
    }

    public function withService(bool $showService = true): static
    {
        $this->showService = $showService;

        return $this;
    }

    protected function query(): void
    {
        $this->perPage = config('web.pagination_size');
        $this->query->with('service')->latest();
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('username', 'Username')->sortable(),
            ...($this->showService ? [TextColumn::make('service', 'Service')->value(fn (DatabaseUser $user): string => trim(config("service.services.{$user->service?->name}.label").' '.$user->service?->version))] : []),
            $this->showHost
                ? TextColumn::make('host', 'Host')->sortable()->value(fn (DatabaseUser $user): string => $this->isHostless($user) ? '-' : $user->host)
                : Column::data('host'),
            EnumColumn::make('permission', 'Permission'),
            ComponentColumn::create('databases', 'Linked databases', 'DatabaseUserDatabases'),
            DateTimeColumn::make('created_at', 'Created at')->sortable()->toLocal(),
            EnumColumn::make('status', 'Status')->sortable(),
            Column::data('id'),
            Column::data('server_id'),
            Column::data('service_id'),
            ActionsColumn::make(),
        ];
    }

    private function isHostless(DatabaseUser $user): bool
    {
        $handler = $user->service?->hasHandler() ? $user->service->handler() : null;

        return $handler instanceof Database && ! $handler->usesHost();
    }
}
