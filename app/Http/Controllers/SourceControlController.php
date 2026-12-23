<?php

namespace App\Http\Controllers;

use App\Actions\GithubApp\EditGithubAppSourceControl;
use App\Actions\SourceControl\CheckSourceControlConnection;
use App\Actions\SourceControl\ConnectSourceControl;
use App\Actions\SourceControl\DeleteSourceControl;
use App\Actions\SourceControl\EditSourceControl;
use App\Http\Resources\SourceControlResource;
use App\Models\SourceControl;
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
use Spatie\RouteAttributes\Attributes\Where;

#[Prefix('settings/source-controls')]
#[Middleware(['auth'])]
class SourceControlController extends Controller
{
    #[Get('/', name: 'source-controls')]
    public function index(): Response
    {
        $this->authorize('viewAny', SourceControl::class);

        $user = user();
        $sourceControls = SourceControl::getByProjectId($user->current_project_id, $user)
            ->simplePaginate(config('web.pagination_size'), pageName: 'sourceControlsPage');

        return Inertia::render('source-controls/index', [
            'sourceControls' => SourceControlResource::collection($sourceControls),
        ]);
    }

    #[Get('/json', name: 'source-controls.json')]
    public function json(): ResourceCollection
    {
        $this->authorize('viewAny', SourceControl::class);

        $user = user();
        $sourceControls = SourceControl::getByProjectId($user->current_project_id, $user)
            ->get();

        return SourceControlResource::collection($sourceControls);
    }

    #[Get('/{source_control}/status', name: 'source-controls.status')]
    public function status(SourceControl $sourceControl): JsonResponse
    {
        $this->authorize('view', $sourceControl);

        return response()->json(['connected' => app(CheckSourceControlConnection::class)->check($sourceControl)]);
    }

    #[Get('/{source_control}/repos', name: 'source-controls.repos')]
    public function repos(SourceControl $sourceControl): JsonResponse
    {
        $this->authorize('view', $sourceControl);

        return response()->json($sourceControl->provider()->getRepos());
    }

    #[Get('/{source_control}/repos/nocache', name: 'source-controls.repos.nocache')]
    public function liveRepos(SourceControl $sourceControl): JsonResponse
    {
        $this->authorize('view', $sourceControl);

        return response()->json($sourceControl->provider()->getRepos(false));
    }

    #[Get('/{source_control}/branches/{repo}', name: 'source-controls.branches')]
    #[Where('repo', '.*')]
    public function branches(SourceControl $sourceControl, string $repo): JsonResponse
    {
        $this->authorize('view', $sourceControl);

        return response()->json($sourceControl->provider()->getBranches($repo));
    }

    #[Get('/{source_control}/branches/nocache/{repo}', name: 'source-controls.branches.nocache')]
    #[Where('repo', '.*')]
    public function liveBranches(SourceControl $sourceControl, string $repo): JsonResponse
    {
        $this->authorize('view', $sourceControl);

        return response()->json($sourceControl->provider()->getBranches($repo, false));
    }

    #[Post('/', name: 'source-controls.store')]
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', SourceControl::class);

        $user = user();
        $projectId = $request->boolean('global') ? null : $user->currentProject?->id;

        $this->authorize('assignToProject', [SourceControl::class, $projectId]);

        app(ConnectSourceControl::class)->connect($user, $request->all(), $projectId);

        return back()->with('success', 'Source control created.');
    }

    #[Patch('/{sourceControl}', name: 'source-controls.update')]
    public function update(Request $request, SourceControl $sourceControl): RedirectResponse
    {
        $this->authorize('update', $sourceControl);

        $projectId = $request->boolean('global') ? null : user()->currentProject?->id;

        $this->authorize('assignToProject', [SourceControl::class, $projectId]);

        if ($sourceControl->isGithubApp()) {
            app(EditGithubAppSourceControl::class)->edit($sourceControl, $request->all(), $projectId);
        } else {
            app(EditSourceControl::class)->edit($sourceControl, $request->all(), $projectId);
        }

        return back()->with('success', 'Source control updated.');
    }

    #[Delete('{sourceControl}', name: 'source-controls.destroy')]
    public function destroy(SourceControl $sourceControl): RedirectResponse
    {
        $this->authorize('delete', $sourceControl);

        app(DeleteSourceControl::class)->delete($sourceControl);

        return to_route('source-controls')->with('success', 'Source control deleted.');
    }
}
