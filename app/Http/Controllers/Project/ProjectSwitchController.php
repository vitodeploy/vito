<?php

namespace App\Http\Controllers\Project;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Prefix;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[Prefix('settings/projects')]
#[Middleware(['auth'])]
class ProjectSwitchController extends Controller
{
    #[Patch('switch/{project}', name: 'projects.switch')]
    public function __invoke(Project $project): RedirectResponse
    {
        $this->authorize('view', $project);

        user()->update([
            'current_project_id' => $project->id,
        ]);

        $previousUrl = URL::previous();
        $previousRequest = Request::create($previousUrl);

        try {
            $previousRoute = app('router')->getRoutes()->match($previousRequest);
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return redirect()->route('servers');
        }

        if (count($previousRoute->parameters()) > 0 || ! Route::has((string) $previousRoute->getName())) {
            return redirect()->route('servers');
        }

        return redirect()->route($previousRoute->getName());
    }
}
