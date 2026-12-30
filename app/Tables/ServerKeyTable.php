<?php

namespace App\Tables;

use App\Actions\Server\GetServerKeys;
use App\Models\Server;
use Forjed\InertiaTable\Column;
use Forjed\InertiaTable\Columns\ActionsColumn;
use Forjed\InertiaTable\Columns\TextColumn;
use Forjed\InertiaTable\Table;

class ServerKeyTable extends Table
{
    protected string $defaultSort = 'name';

    protected function query(): void
    {
        $this->perPage = config('web.pagination_size');
        $this->query->with('project');
    }

    protected function columns(): array
    {
        $keys = app(GetServerKeys::class);

        return [
            Column::make('select', '')->value(fn (): null => null)->fit(),
            TextColumn::make('name', 'Server')->sortable(),
            TextColumn::make('project.name', 'Project'),
            TextColumn::make('provider', 'Provider')->value($keys->providerLabel(...)),
            Column::make('last_rotated', 'Last rotated')->value(fn (): null => null),
            Column::make('schedule', 'Schedule')->value(fn (): null => null),
            Column::make('state', 'State')->value(fn (): null => null),
            Column::data('id'),
            Column::data('key', fn (Server $server): array => $keys->describe($server, user())),
            ActionsColumn::make(),
        ];
    }

    protected function searchable(): array
    {
        return ['name', 'ip'];
    }
}
