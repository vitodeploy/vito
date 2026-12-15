<?php

namespace App\Actions\Server;

use App\Enums\UserRole;
use App\Models\Server;
use App\Models\User;
use App\Models\UserProject;
use App\Notifications\PackageUpdatesAwaitingAction;
use Illuminate\Support\Facades\Notification;

class NotifyPackageUpdatesAwaiting
{
    /**
     * @param  list<string>  $packages
     */
    public function notify(Server $server, array $packages): void
    {
        $users = User::query()
            ->whereIn('id', UserProject::query()
                ->where('project_id', $server->project_id)
                ->whereIn('role', [UserRole::OWNER, UserRole::ADMIN])
                ->whereNotNull('user_id')
                ->select('user_id'))
            ->get();

        Notification::send($users, new PackageUpdatesAwaitingAction($server, $packages));
    }
}
