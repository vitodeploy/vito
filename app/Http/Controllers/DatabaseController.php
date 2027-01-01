<?php

namespace App\Http\Controllers;

use App\Actions\Database\CreateDatabase;
use App\Actions\Database\DeleteDatabase;
use App\Actions\Database\SyncDatabases;
use App\Http\Resources\DatabaseResource;
use App\Http\Resources\DatabaseServiceResource;
use App\Models\Database;
use App\Models\Server;
use App\Models\Service;
use App\Services\Database\Database as DatabaseHandler;
use App\Tables\Servers\DatabaseTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('servers/{server}/database')]
#[Middleware(['auth', 'has-project'])]
class DatabaseController extends Controller
{
    #[Get('/', name: 'databases')]
    public function index(Server $server): Response
    {
        $this->authorize('viewAny', [Database::class, $server]);

        $services = $server->databaseServices()->get();
        $usesCharsets = $services->isEmpty() || $services->contains(function (Service $service): bool {
            $handler = $service->hasHandler() ? $service->handler() : null;

            return ! $handler instanceof DatabaseHandler || $handler->usesCharsets();
        });

        return Inertia::render('databases/index', [
            'databases' => DatabaseTable::make($server->databases())
                ->withCharsets($usesCharsets)
                ->withService($services->count() > 1)
                ->simplePaginate(),
        ]);
    }

    #[Get('/json', name: 'databases.json')]
    public function json(Server $server): ResourceCollection
    {
        $this->authorize('viewAny', [Database::class, $server]);

        return DatabaseResource::collection($server->databases()->with('service')->get());
    }

    #[Get('/services', name: 'databases.services')]
    public function services(Server $server): ResourceCollection
    {
        $this->authorize('viewAny', [Database::class, $server]);

        return DatabaseServiceResource::collection($server->databaseServices()->get());
    }

    #[Get('/charsets', name: 'databases.charsets')]
    public function charsets(Request $request, Server $server): JsonResponse
    {
        $this->authorize('view', $server);

        return response()->json(array_keys($this->service($request, $server)?->type_data['charsets'] ?? []));
    }

    #[Get('/collations/{charset?}', name: 'databases.collations')]
    public function collations(Request $request, Server $server, ?string $charset = null): JsonResponse
    {
        $this->authorize('view', $server);

        $service = $this->service($request, $server);
        $handler = $service?->hasHandler() ? $service->handler() : null;

        if (! $charset) {
            $charset = $handler instanceof DatabaseHandler ? $handler->defaultCharset() : '';
        }

        $collations = $service?->type_data['charsets'][$charset] ?? [];

        return response()->json([
            'default' => $handler instanceof DatabaseHandler ? ($handler->defaultCollation($charset) ?: null) : ($collations['default'] ?? null),
            'list' => $collations['list'] ?? [],
        ]);
    }

    #[Post('/', name: 'databases.store')]
    public function store(Request $request, Server $server): RedirectResponse
    {
        $this->authorize('create', [Database::class, $server]);

        app(CreateDatabase::class)->create($server, $request->all());

        return back()
            ->with('success', 'Database created successfully.');
    }

    #[Patch('/sync', name: 'databases.sync')]
    public function sync(Server $server): RedirectResponse
    {
        $this->authorize('create', [Database::class, $server]);

        app(SyncDatabases::class)->sync($server);

        return back()
            ->with('success', 'Databases synced successfully.');
    }

    #[Delete('/{database}', name: 'databases.destroy')]
    public function destroy(Server $server, Database $database): RedirectResponse
    {
        $this->authorize('delete', [$database, $server]);

        app(DeleteDatabase::class)->delete($server, $database);

        return back()
            ->with('success', 'Database deleted successfully.');
    }

    private function service(Request $request, Server $server): ?Service
    {
        /** @var ?Service $service */
        $service = $server->databaseServices()->find($request->integer('service')) ?? $server->database();

        return $service;
    }
}
