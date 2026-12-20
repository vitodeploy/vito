<?php

namespace App\Actions\Server\Security;

use App\Enums\SecurityControlStatus;
use App\Jobs\Server\Security\ApplyPasswordAuthJob;
use App\Models\Server;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManagePasswordAuth
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Server $server, array $input): void
    {
        Validator::make($input, [
            'enabled' => ['required', 'boolean'],
        ])->validate();

        $enabled = (bool) $input['enabled'];

        try {
            $server->updateSecurity(fn (array $security): array => [...$security, 'password_authentication' => array_merge($security['password_authentication'] ?? [], [
                'enabled' => $enabled,
                'status' => SecurityControlStatus::UPDATING->value,
            ])]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['enabled' => 'Updates are being refreshed. Try again in a moment.']);
        }

        dispatch(new ApplyPasswordAuthJob($server, $enabled))->onQueue('ssh');
    }
}
