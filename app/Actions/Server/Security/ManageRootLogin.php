<?php

namespace App\Actions\Server\Security;

use App\Enums\SecurityControlStatus;
use App\Jobs\Server\Security\ApplyRootLoginJob;
use App\Models\Server;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManageRootLogin
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(Server $server, array $input): void
    {
        Validator::make($input, [
            'enabled' => ['required', 'boolean'],
        ])->validate();

        $enabled = (bool) $input['enabled'];

        if (! $enabled && $server->getSshUser() === 'root') {
            throw ValidationException::withMessages([
                'enabled' => 'Vito connects to this server as root. Switch to a non-root SSH user before disabling root login.',
            ]);
        }

        try {
            $server->updateSecurity(fn (array $security): array => [...$security, 'root_login' => array_merge($security['root_login'] ?? [], [
                'enabled' => $enabled,
                'status' => SecurityControlStatus::UPDATING->value,
            ])]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['enabled' => 'Updates are being refreshed. Try again in a moment.']);
        }

        dispatch(new ApplyRootLoginJob($server, $enabled))->onQueue('ssh');
    }
}
