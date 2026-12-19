<?php

namespace App\Actions\Server;

use App\Enums\ServerStatus;
use App\Jobs\Server\UpdateJob;
use App\Models\Server;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Update
{
    /**
     * @param  array<string, mixed>|null  $input
     *
     * @throws ValidationException
     */
    public function update(Server $server, bool $notify = false, ?array $input = null, bool $includeKernel = true): void
    {
        $kernelConfirmed = $includeKernel ? null : false;

        if ($input !== null) {
            Validator::make($input, ['kernel_approved' => ['required', 'boolean']])->validate();
            $kernelConfirmed = (bool) $input['kernel_approved'];

            if ($kernelConfirmed !== $server->kernelUpdatesApproved()) {
                throw ValidationException::withMessages([
                    'kernel_approved' => 'Kernel update approval has changed. Review the updates and confirm again.',
                ]);
            }
        }

        $server->status = ServerStatus::UPDATING;
        $server->save();
        dispatch(new UpdateJob($server, $notify, $kernelConfirmed))->onQueue('ssh');
    }
}
