<?php

namespace App\Http\Middleware;

use App\Actions\Bootstrap\GetBootstrap;
use App\Actions\Server\RotateServerKey;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\DatabaseServiceResource;
use App\Http\Resources\EnvironmentResource;
use App\Http\Resources\EnvironmentSummaryResource;
use App\Http\Resources\NetworkResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\ServerResource;
use App\Http\Resources\SiteResource;
use App\Http\Resources\UserResource;
use App\Models\Application;
use App\Models\Environment;
use App\Models\Network;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        /** @var ?User $user */
        $user = $request->user();
        $currentProject = $user?->currentProject;
        $canSeeCurrentProject = $user && $currentProject && $user->can('view', $currentProject);
        if ($user && (! $currentProject || ! $canSeeCurrentProject)) {
            $user->ensureHasDefaultProject();
            $user->unsetRelation('currentProject');
            $currentProject = $user->currentProject;
        }

        $data = [];
        if ($request->route('server')) {
            /** @var Server $server */
            $server = $request->route('server');
            if ($user && $user->can('view', $server) && $user->current_project_id !== $server->project_id) {
                $user->current_project_id = $server->project_id;
                $user->save();
            }

            $data['server'] = ServerResource::make($server);

            if ($user && $user->can('view', $server)) {
                $data['serverDatabaseServices'] = fn () => DatabaseServiceResource::collection($server->databaseServices()->get());
            }

            if ($request->route('site')) {
                /** @var Site $site */
                $site = $request->route('site');
                $site->load('hostedDomains.ssl', 'workers');
                $data['site'] = SiteResource::make($site);
            }
        }

        if ($request->route('network')) {
            /** @var Network $network */
            $network = $request->route('network');
            if ($user && $user->can('view', $network)) {
                if ($user->current_project_id !== $network->project_id) {
                    $user->current_project_id = $network->project_id;
                    $user->save();
                    $user->unsetRelation('currentProject');
                    $currentProject = $user->currentProject;
                }

                $data['network'] = fn () => NetworkResource::make(
                    $network->load('serverProvider')->loadCount('servers')
                );
            }
        }

        if ($request->route('application')) {
            /** @var Application $application */
            $application = $request->route('application');
            if ($user && $user->can('view', $application)) {
                if ($user->current_project_id !== $application->project_id) {
                    $user->current_project_id = $application->project_id;
                    $user->save();
                    $user->unsetRelation('currentProject');
                    $currentProject = $user->currentProject;
                }

                $data['application'] = fn () => ApplicationResource::make($application);
                $data['environments'] = fn () => EnvironmentSummaryResource::collection($application->environments()->orderBy('id')->get());
                $data['applicationCan'] = fn () => [
                    'update' => $user->can('update', $application),
                    'createEnvironment' => $user->can('create', [Environment::class, $application]),
                ];

                if ($request->route('environment')) {
                    /** @var Environment $environment */
                    $environment = $request->route('environment');
                    if ($user->can('view', [$environment, $application])) {
                        $data['environment'] = fn () => EnvironmentResource::make($environment->loadCount('components')->loadExists(['components as needs_redeploy' => fn ($query) => $query->where('needs_redeploy', true)]));
                    }
                }
            }
        }

        if ($user && $currentProject && $request->is('applications', 'applications/*') && $user->can('viewAny', [Application::class, $currentProject])) {
            $data['projectApplications'] = fn () => Application::query()->where('project_id', $currentProject->id)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Application $item): array => ['id' => $item->id, 'name' => $item->name]);
        }

        if ($user?->can('viewKeyRotation', Server::class)) {
            $data['servers_needing_key_attention'] = fn (): int => app(RotateServerKey::class)->countNeedingAttention();
        }

        return [
            ...parent::share($request),
            ...$data,
            'name' => config('app.name'),
            'version' => config('app.version'),
            'env' => config('app.env'),
            'demo' => config('app.demo'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => $user ? [
                'user' => UserResource::make($user->load('projects')),
                'currentProject' => ProjectResource::make($currentProject),
            ] : null,
            'csrf_token' => csrf_token(),
            'bootstrap_version' => app(GetBootstrap::class)->version(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'danger' => fn () => $request->session()->get('danger'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
                'gray' => fn () => $request->session()->get('gray'),
                'data' => fn () => $request->session()->get('data'),
            ],
        ];
    }
}
