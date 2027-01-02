<?php

namespace App\Http\Controllers;

use App\Actions\Dashboard\GetDashboardOverview;
use App\Actions\Dashboard\GetFleetResources;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\DeferProp;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;

#[Middleware('has-project')]
class HomeController extends Controller
{
    #[Get('/', name: 'home')]
    public function __invoke(Request $request): Response|RedirectResponse
    {
        if (! auth()->check()) {
            return redirect()->route('login');
        }

        $project = user()->currentProject;

        $this->authorize('view', $project);

        $range = app(GetFleetResources::class)->range($request->query('range'));

        $overview = app(GetDashboardOverview::class);
        $inventory = null;
        $loadInventory = function () use (&$inventory, $overview, $project): array {
            return $inventory ??= $overview->inventory($project);
        };

        $stamp = fn (array $payload): array => [...$payload, 'project_id' => $project->id];

        return Inertia::render('dashboard/index', [
            'project_id' => Inertia::always($project->id),
            'range' => $range,
            'inventory' => $loadInventory,
            'overview' => fn (): array|DeferProp => ($cached = $overview->cached($project, $loadInventory())) === null
                ? Inertia::defer(fn (): array => $stamp($overview->get($project)))
                : $stamp($cached),
            'resources' => Inertia::defer(fn (): array => $stamp(app(GetFleetResources::class)->get($project, $range)), 'resources'),
            'sparklines' => Inertia::defer(fn (): array => $stamp(['servers' => app(GetFleetResources::class)->sparklines($project)]), 'resources'),
        ]);
    }
}
