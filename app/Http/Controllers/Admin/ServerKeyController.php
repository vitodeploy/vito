<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Server\GetServerKeys;
use App\Actions\Server\ManageServerKeys;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\ServerProviders\Custom;
use App\Tables\ServerKeyTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

#[Prefix('admin/server-keys')]
#[Middleware(['auth', 'must-be-admin'])]
class ServerKeyController extends Controller
{
    #[Get('/', name: 'server-keys')]
    public function index(Request $request): Response
    {
        $this->authorize('viewKeyRotation', Server::class);

        $overview = app(GetServerKeys::class)->overview(user());
        $filter = $request->query('filter');
        $query = match ($filter) {
            'attention' => Server::query()->whereKey(array_column($overview['attention'], 'id')),
            'custom' => Server::query()->where('provider', Custom::id()),
            'provider' => Server::query()->where('provider', '!=', Custom::id()),
            default => Server::query(),
        };

        return Inertia::render('server-keys/index', [
            'servers' => ServerKeyTable::make($query)->paginate(),
            'filter' => in_array($filter, ['attention', 'custom', 'provider'], true) ? $filter : 'all',
            'counts' => $overview['counts'],
            'attention' => $overview['attention'],
            'previousKeyIds' => $overview['previous_key_ids'],
            'sharedKeyServers' => $overview['shared_key_servers'],
        ]);
    }

    #[Post('/rotate', name: 'server-keys.rotate')]
    public function rotate(Request $request): RedirectResponse
    {
        $this->authorize('viewKeyRotation', Server::class);

        $result = app(ManageServerKeys::class)->rotate($request->all());

        return $this->backWith($result, 'The keys of :count server(s) are being rotated.');
    }

    #[Post('/remove-previous', name: 'server-keys.remove-previous')]
    public function removePrevious(Request $request): RedirectResponse
    {
        $this->authorize('viewKeyRotation', Server::class);

        $result = app(ManageServerKeys::class)->removePrevious($request->all());

        return $this->backWith($result, 'The previous keys of :count server(s) are being removed.');
    }

    #[Put('/schedule', name: 'server-keys.schedule')]
    public function schedule(Request $request): RedirectResponse
    {
        $this->authorize('viewKeyRotation', Server::class);

        app(ManageServerKeys::class)->schedule($request->all());

        return back()->with('success', 'The rotation schedule was saved.');
    }

    /**
     * @param  array{queued: int, skipped: list<string>}  $result
     */
    private function backWith(array $result, string $message): RedirectResponse
    {
        $response = back()->with('success', __($message, ['count' => $result['queued']]));

        return $result['skipped'] === []
            ? $response
            : $response->with('warning', 'Skipped: '.implode(', ', $result['skipped']).'.');
    }
}
