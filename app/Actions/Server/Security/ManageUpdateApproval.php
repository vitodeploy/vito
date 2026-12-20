<?php

namespace App\Actions\Server\Security;

use App\Actions\Server\BroadcastServerUpdate;
use App\Enums\ServerStatus;
use App\Models\Server;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
        $this->locked($server, function () use ($server, $input): void {
            $this->validate($server, $input);
            $stored = $server->feature_data['package_updates'] ?? [];

            if ((bool) ($input['kernel'] ?? false)) {
                $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, ['kernel_approved' => (bool) $input['approved']]));

                return;
            }

            $package = $input['package'];
            $approved = array_values(array_diff($stored['approved'] ?? [], [$package]));
            $ignored = $stored['ignored'] ?? [];
            unset($ignored[$package]);

            if (array_key_exists('ignored', $input)) {
                if ((bool) $input['ignored']) {
                    $ignored[$package] = $input['candidate'];
                }
            } elseif ((bool) $input['approved']) {
                $approved[] = $package;
            }

            $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'approved' => $approved,
                'ignored' => $ignored,
            ]));
        });

        app(BroadcastServerUpdate::class)->broadcast($server);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function approvePending(Server $server, array $input): void
    {
        $this->locked($server, function () use ($server, $input): void {
            $candidates = collect($server->packageUpdates())
                ->where('kind', 'held_back')
                ->where('approved', false)
                ->where('ignored', false)
                ->pluck('candidate', 'name')
                ->all();

            if ($candidates === []) {
                throw ValidationException::withMessages(['package' => 'There are no pending held-back upgrades to approve.']);
            }

            Validator::make($input, [
                'candidates' => [
                    'required',
                    'array',
                    function (string $attribute, mixed $value, Closure $fail) use ($candidates, $input): void {
                        if (! Server::sameCandidates($input['candidates'] ?? null, $candidates)) {
                            $fail('The available updates have changed. Refresh the page and try again.');
                        }
                    },
                ],
            ])->validate();

            $pending = array_keys($candidates);

            $stored = $server->feature_data['package_updates'] ?? [];
            $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'approved' => array_values(array_unique([...$stored['approved'] ?? [], ...$pending])),
            ]));
        });

        app(BroadcastServerUpdate::class)->broadcast($server);
    }

    /**
     * @return array{held_back: array<string, string>, kernel: array<string, string>, project_id: int}
     */
    public function consume(Server $server, bool $includeKernel = true): array
    {
        return $server->withPackageUpdatesLock(function () use ($server, $includeKernel): array {
            $stored = $server->feature_data['package_updates'] ?? [];
            $packages = array_intersect_key($this->candidates($server, 'held_back'), array_flip($stored['approved'] ?? []));
            $kernel = $includeKernel && ($stored['kernel_approved'] ?? false) ? $this->candidates($server, 'kernel') : [];

            $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'approved' => [],
                'kernel_approved' => $includeKernel ? false : (bool) ($stored['kernel_approved'] ?? false),
            ]));

            return [
                'held_back' => $packages,
                'kernel' => $kernel,
                'project_id' => $server->project_id,
            ];
        });
    }

    /**
     * @param  array{held_back: array<string, string>, kernel: array<string, string>, project_id: int}  $consumed
     */
    public function restore(Server $server, array $consumed): void
    {
        $server->withPackageUpdatesLock(function () use ($server, $consumed): void {
            if ($server->project_id !== $consumed['project_id']) {
                return;
            }

            $stored = $server->feature_data['package_updates'] ?? [];
            $ignored = $stored['ignored'] ?? [];
            $heldBack = array_keys(array_filter(
                array_intersect_assoc($consumed['held_back'], $this->candidates($server, 'held_back')),
                fn (string $candidate, string $name): bool => ($ignored[$name] ?? null) !== $candidate,
                ARRAY_FILTER_USE_BOTH
            ));
            $kernel = $consumed['kernel'] !== [] && Server::sameCandidates($consumed['kernel'], $this->candidates($server, 'kernel'));

            $server->jsonUpdate('feature_data', 'package_updates', array_merge($stored, [
                'approved' => array_values(array_unique([...$stored['approved'] ?? [], ...$heldBack])),
                'kernel_approved' => (bool) ($stored['kernel_approved'] ?? false) || $kernel,
            ]));
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(Server $server, array $input): void
    {
        $kernel = (bool) ($input['kernel'] ?? false);
        $stale = 'The available updates have changed. Refresh the page and try again.';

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
            'candidate' => $kernel ? ['prohibited'] : [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail) use ($server, $input, $stale): void {
                    $package = $input['package'] ?? null;
                    $current = is_string($package) ? ($this->candidates($server, 'held_back')[$package] ?? null) : null;
                    if ($current !== null && $current !== $value) {
                        $fail($stale);
                    }
                },
            ],
            'candidates' => $kernel && (bool) ($input['approved'] ?? false) ? [
                'required',
                'array',
                function (string $attribute, mixed $value, Closure $fail) use ($server, $stale, $input): void {
                    $current = $this->candidates($server, 'kernel');
                    if ($current !== [] && ! Server::sameCandidates($input['candidates'] ?? null, $current)) {
                        $fail($stale);
                    }
                },
            ] : ['prohibited'],
            'approved' => ['required_without:ignored', 'prohibits:ignored', 'boolean'],
            'ignored' => $kernel ? ['prohibited'] : ['required_without:approved', 'boolean'],
        ])->validate();
    }

    /**
     * @throws ValidationException
     */
    private function locked(Server $server, callable $callback): void
    {
        $projectId = $server->project_id;

        try {
            $server->withPackageUpdatesLock(function () use ($server, $callback, $projectId): void {
                if ($server->project_id !== $projectId) {
                    throw ValidationException::withMessages(['package' => 'This server was moved to another project. Refresh the page and try again.']);
                }

                if ($server->status === ServerStatus::UPDATING) {
                    throw ValidationException::withMessages(['package' => 'Updates are being applied. Try again once the update run finishes.']);
                }

                $callback();
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['package' => 'Updates are being refreshed. Try again in a moment.']);
        }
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
