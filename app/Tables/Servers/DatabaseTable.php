<?php

namespace App\Tables\Servers;

use App\Models\Database;
use Forjed\InertiaTable\Column;
use Forjed\InertiaTable\Columns\ActionsColumn;
use Forjed\InertiaTable\Columns\DateTimeColumn;
use Forjed\InertiaTable\Columns\EnumColumn;
use Forjed\InertiaTable\Columns\TextColumn;
use Forjed\InertiaTable\Table;

class DatabaseTable extends Table
{
    protected bool $showService = false;

    protected bool $showCharsets = false;

    public function withService(bool $showService = true): static
    {
        $this->showService = $showService;

        return $this;
    }

    public function withCharsets(bool $showCharsets = true): static
    {
        $this->showCharsets = $showCharsets;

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
            TextColumn::make('name', 'Name')->withIcon('database')->sortable(),
            ...($this->showService ? [TextColumn::make('service', 'Service')->value(fn (Database $database): string => trim(config("service.services.{$database->service?->name}.label").' '.$database->service?->version))] : []),
            ...($this->showCharsets ? [
                TextColumn::make('charset', 'Charset')->sortable(),
                TextColumn::make('collation', 'Collation')->sortable(),
            ] : []),
            DateTimeColumn::make('created_at', 'Created at')->sortable()->toLocal(),
            EnumColumn::make('status', 'Status')->sortable(),
            Column::data('id'),
            Column::data('server_id'),
            Column::data('service_id'),
            ActionsColumn::make(),
        ];
    }
}
