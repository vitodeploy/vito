<?php

namespace App\Actions\Server\Security;

use App\Actions\Server\BroadcastServerUpdate;
use App\Models\Server;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManageUpdateApproval
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Server $server, array $input): void
    {
        $this->validate($server, $input);

        $server->refresh();
        $stored = $server->feature_data['package_updates'] ?? [];

        if ((bool) ($input['kernel'] ?? false)) {
            $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, ['kernel_approved' => (bool) $input['approved']]));
            app(BroadcastServerUpdate::class)->broadcast($server);

            return;
        }

        $package = $input['package'];
        $approved = array_values(array_diff($stored['approved'] ?? [], [$package]));
        $ignored = $stored['ignored'] ?? [];
        unset($ignored[$package]);

        if (array_key_exists('ignored', $input)) {
            if ((bool) $input['ignored']) {
                $ignored[$package] = collect($server->packageUpdates())->firstWhere('name', $package)['candidate'] ?? '';
            }
        } elseif ((bool) $input['approved']) {
            $approved[] = $package;
        }

        $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
            'approved' => $approved,
            'ignored' => $ignored,
        ]));
        app(BroadcastServerUpdate::class)->broadcast($server);
    }

    /**
     * @throws ValidationException
     */
    public function approvePending(Server $server): void
    {
        $server->refresh();
        $pending = collect($server->packageUpdates())
            ->where('kind', 'held_back')
            ->where('approved', false)
            ->where('ignored', false)
            ->pluck('name')
            ->all();

        if ($pending === []) {
            throw ValidationException::withMessages(['package' => 'There are no pending held-back upgrades to approve.']);
        }

        $stored = $server->feature_data['package_updates'] ?? [];
        $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
            'approved' => array_values(array_unique([...$stored['approved'] ?? [], ...$pending])),
        ]));
        app(BroadcastServerUpdate::class)->broadcast($server);
    }

    /**
     * @return array{held_back: array<string, string>, kernel: array<string, string>}
     */
    public function consume(Server $server): array
    {
        $server->refresh();
        $stored = $server->feature_data['package_updates'] ?? [];
        $packages = array_intersect_key($this->candidates($server, 'held_back'), array_flip($stored['approved'] ?? []));
        $kernel = ($stored['kernel_approved'] ?? false) ? $this->candidates($server, 'kernel') : [];

        $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
            'approved' => [],
            'kernel_approved' => false,
        ]));

        return [
            'held_back' => $packages,
            'kernel' => $kernel,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(Server $server, array $input): void
    {
        $kernel = (bool) ($input['kernel'] ?? false);

        Validator::make($input, [
            'kernel' => [
                'nullable',
                'boolean',
                function (string $attribute, mixed $value, Closure $fail) use ($server, $input): void {
                    if ($value && (bool) ($input['approved'] ?? false) && $this->names($server, 'kernel') === []) {
                        $fail('There are no kernel updates to approve.');
                    }
                },
            ],
            'package' => $kernel ? ['prohibited'] : ['required', 'string', Rule::in($this->names($server, 'held_back'))],
            'approved' => ['required_without:ignored', 'prohibits:ignored', 'boolean'],
            'ignored' => $kernel ? ['prohibited'] : ['required_without:approved', 'boolean'],
        ])->validate();
    }

    /**
     * @return list<string>
     */
    private function names(Server $server, string $kind): array
    {
        return collect($server->packageUpdates())
            ->where('kind', $kind)
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function candidates(Server $server, string $kind): array
    {
        return collect($server->packageUpdates())
            ->where('kind', $kind)
            ->pluck('candidate', 'name')
            ->all();
    }
}
