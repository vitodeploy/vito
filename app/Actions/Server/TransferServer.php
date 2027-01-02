<?php

namespace App\Actions\Server;

use App\Actions\Dashboard\GetDashboardOverview;
use App\Enums\ServerStatus;
use App\Models\Component;
use App\Models\EnvironmentAttachment;
use App\Models\NetworkServer;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransferServer
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function transfer(User $user, Server $server, array $input): Server
    {
        $this->validate($user, $input);

        $project = Project::query()->findOrFail($input['project_id']);
        Gate::forUser($user)->authorize('create', [Server::class, $project]);

        $runLock = $server->updateRunLock();
        if (! $runLock->get()) {
            throw ValidationException::withMessages(['project_id' => 'Wait for the update run to finish before transferring this server.']);
        }

        try {
            [$transferred, $previousProjectId] = $server->withPackageUpdatesLock(fn (): array => DB::transaction(fn (): array => $this->move($server, $project)), false);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['project_id' => 'Updates are being refreshed. Try again in a moment.']);
        } finally {
            $runLock->release();
        }

        GetDashboardOverview::forget($previousProjectId);
        GetDashboardOverview::forget($project->id);

        return $transferred;
    }

    /**
     * @return array{Server, int}
     *
     * @throws ValidationException
     */
    private function move(Server $server, Project $project): array
    {
        $server = Server::query()->lockForUpdate()->findOrFail($server->id);
        $previousProjectId = $server->project_id;

        if ($server->status === ServerStatus::UPDATING) {
            throw ValidationException::withMessages(['project_id' => 'Wait for the update run to finish before transferring this server.']);
        }

        if ($server->project_id !== $project->id
            && NetworkServer::query()->where('server_id', $server->id)->exists()) {
            throw ValidationException::withMessages([
                'project_id' => 'Remove the server from its networks and wait for removal to complete before transferring it.',
            ]);
        }

        if (EnvironmentAttachment::query()->where('server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Detach the resources hosted by this server and finish cleanup before transferring it.']);
        }

        $environments = $server->components()->with('environment.application')->get()
            ->map(fn (Component $component): string => $component->environment->application->name.' / '.$component->environment->name)
            ->unique();

        if ($environments->isNotEmpty()) {
            throw ValidationException::withMessages([
                'project_id' => __('This server hosts components in the following environments: :environments. Remove them before transferring it.', [
                    'environments' => $environments->implode(', '),
                ]),
            ]);
        }

        if ($server->project_id !== $project->id && isset($server->feature_data['package_updates'])) {
            $server->jsonUpdate('feature_data', 'package_updates', [
                ...$server->feature_data['package_updates'],
                'approved' => [],
                'kernel_approved' => false,
                'ignored' => [],
                'notified' => [],
            ], false);
        }

        $server->project_id = $project->id;
        $server->save();

        return [$server, $previousProjectId];
    }

    private function validate(User $user, array $input): void
    {
        $rules = [
            'project_id' => [
                'required',
                Rule::in($user->allProjects()->pluck('id')->toArray()),
            ],
        ];

        Validator::make($input, $rules)->validate();
    }
}
