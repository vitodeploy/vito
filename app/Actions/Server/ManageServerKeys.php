<?php

namespace App\Actions\Server;

use App\Enums\ServerKeyState;
use App\Enums\ServerStatus;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\Server;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManageServerKeys
{
    private const HELD = 'held';

    private const REMOVAL_HOURS = [0, 24, 168];

    public function __construct(private RotateServerKey $rotate) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{queued: int, skipped: list<string>}
     *
     * @throws ValidationException
     */
    public function rotate(array $input): array
    {
        $validated = $this->validate($input, [
            'remove_previous_after' => ['sometimes', 'nullable', 'integer', Rule::in(self::REMOVAL_HOURS)],
            'force' => ['sometimes', 'boolean'],
        ]);
        $force = (bool) ($validated['force'] ?? false);
        $changes = [];
        if (array_key_exists('remove_previous_after', $validated)) {
            $hours = $validated['remove_previous_after'];
            $changes['remove_previous_after'] = $hours === null ? null : (int) $hours;
        }

        return $this->queue(
            $this->servers($validated),
            function (Server $server) use ($force): ?string {
                $reason = $this->skipReason($server);

                return $force && $reason === self::HELD ? null : $reason;
            },
            fn (Server $server) => $this->rotate->start($server, $changes, $force && $this->skipReason($server) === self::HELD),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{queued: int, skipped: list<string>}
     *
     * @throws ValidationException
     */
    public function removePrevious(array $input): array
    {
        return $this->queue(
            $this->servers($this->validate($input)),
            fn (Server $server): ?string => match (true) {
                ! $this->rotate->hasPreviousKey($server) => 'no previous key',
                ! $this->rotate->isReachable($server) => 'offline',
                default => null,
            },
            fn (Server $server) => dispatch(new RotateServerKeyJob($server, finish: true))->onQueue('ssh'),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function schedule(array $input): void
    {
        $validated = $this->validate($input, [
            'days' => ['present', 'nullable', 'integer', Rule::in([30, 60, 90, 180, 365])],
            'remove_previous_after' => [Rule::requiredIf(isset($input['days'])), 'nullable', 'integer', Rule::in(self::REMOVAL_HOURS)],
        ]);
        $schedule = $validated['days'] === null ? null : [
            'days' => (int) $validated['days'],
            'remove_previous_after' => (int) $validated['remove_previous_after'],
        ];

        foreach ($this->servers($validated) as $server) {
            $this->rotate->remember($server, ['schedule' => $schedule]);
        }
    }

    /**
     * Why the key of the server cannot be rotated now.
     */
    public function skipReason(Server $server): ?string
    {
        $state = $this->rotate->state($server);

        return match (true) {
            $server->status === ServerStatus::INSTALLING => 'installing',
            $server->status === ServerStatus::INSTALLATION_FAILED => 'installation failed',
            $state === ServerKeyState::KEY_MISSING => 'key file missing',
            ! $this->rotate->isReachable($server) => 'offline',
            $state === ServerKeyState::HELD => self::HELD,
            default => null,
        };
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @param  callable(Server): ?string  $skipReason
     * @param  callable(Server): mixed  $dispatch
     * @return array{queued: int, skipped: list<string>}
     *
     * @throws ValidationException
     */
    private function queue(Collection $servers, callable $skipReason, callable $dispatch): array
    {
        $ready = [];
        $skipped = [];
        foreach ($servers as $server) {
            $reason = $skipReason($server);
            if ($reason === null) {
                $ready[] = $server;
            } else {
                $skipped[] = "{$server->name} ({$reason})";
            }
        }

        if ($ready === []) {
            throw ValidationException::withMessages(['servers' => 'Nothing to do for: '.implode(', ', $skipped).'.']);
        }

        foreach ($ready as $server) {
            $dispatch($server);
        }

        return ['queued' => count($ready), 'skipped' => $skipped];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return Collection<int, Server>
     */
    private function servers(array $validated): Collection
    {
        return Server::query()->whereKey($validated['servers'])->orderBy('name')->get();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(array $input, array $rules = []): array
    {
        return Validator::make($input, [
            'servers' => ['required', 'array'],
            'servers.*' => ['bail', 'integer', 'distinct', Rule::exists('servers', 'id')],
            ...$rules,
        ])->validate();
    }
}
