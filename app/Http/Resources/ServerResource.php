<?php

namespace App\Http\Resources;

use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Server */
class ServerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'services' => $this->services()->pluck('name', 'type'),
            'user_id' => $this->user_id,
            'provider_id' => $this->provider_id,
            'name' => $this->name,
            'ssh_user' => $this->getSshUser(),
            'ssh_users' => $this->getSshUsers(),
            'ip' => $this->ip,
            'local_ip' => $this->local_ip,
            'port' => $this->port,
            'os' => $this->os->getText(),
            'provider' => $this->provider,
            'provider_data' => $this->provider_data,
            'public_key' => $this->public_key,
            'status' => $this->status->getText(),
            'auto_update' => $this->auto_update,
            'auto_update_schedule' => $this->auto_update_schedule,
            'progress' => $this->progress,
            'progress_step' => $this->progress_step,
            'updates' => $this->updateCounts()['installable'],
            'kernel_updates' => $this->kernel_updates,
            'kernel_updates_approved' => $this->kernelUpdatesApproved(),
            'last_update_check' => $this->last_update_check,
            'status_color' => $this->status->getColor(),
            'features' => $this->features(),
            'warnings' => $this->getWarnings(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
