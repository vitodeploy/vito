<?php

namespace App\Actions\Server;

use App\Enums\ServerKeyState;
use App\Models\Server;
use App\Models\User;
use App\ServerProviders\Custom;

class GetServerKeys
{
    public function __construct(private RotateServerKey $rotate, private ManageServerKeys $manage) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(Server $server, User $user): array
    {
        $state = $this->rotate->state($server);
        $heldReason = $state === ServerKeyState::HELD ? $this->rotate->heldReason($server) : null;
        $error = $this->rotate->lastError($server);
        $keyCreatedAt = $this->rotate->keyCreatedAt($server);

        return [
            'id' => $server->id,
            'name' => $server->name,
            'address' => "{$server->ip}:{$server->port}",
            'project' => $server->project->name,
            'provider' => $server->provider,
            'provider_label' => $this->providerLabel($server),
            'is_custom' => $server->provider === Custom::id(),
            'state' => $state->getText(),
            'state_color' => $state->getColor(),
            'error' => $error === null ? null : str_replace(dirname($server->sshKey()['private_key_path']).'/', '', $error),
            'held_reason' => $heldReason,
            'held_by' => $this->heldBy($heldReason, $user),
            'has_previous_key' => $this->rotate->hasPreviousKey($server),
            'removal_blocked' => $this->rotate->isRemovalBlocked($server),
            'remove_previous_at' => $this->rotate->removesPreviousAt($server),
            'rotated_at' => $this->rotate->rotatedAt($server),
            'key_age_days' => $keyCreatedAt === null ? null : (int) $keyCreatedAt->diffInDays(now()),
            'schedule' => $this->rotate->schedule($server),
            'next_rotation_at' => $this->rotate->nextRotationAt($server)?->toISOString(),
            'skip_reason' => $this->manage->skipReason($server),
            'can_view' => $user->can('view', $server),
        ];
    }

    /**
     * @return array{
     *     counts: array{all: int, attention: int, custom: int, provider: int},
     *     attention: list<array<string, mixed>>,
     *     previous_key_ids: list<int>,
     *     shared_key_servers: list<array{id: int, name: string}>,
     * }
     */
    public function overview(User $user): array
    {
        $servers = Server::query()->with('project')->orderBy('name')->get();
        $attention = $servers->filter($this->rotate->needsAttention(...));
        $custom = $servers->where('provider', Custom::id())->count();

        return [
            'counts' => [
                'all' => $servers->count(),
                'attention' => $attention->count(),
                'custom' => $custom,
                'provider' => $servers->count() - $custom,
            ],
            'attention' => array_values($attention->map(fn (Server $server): array => $this->describe($server, $user))->all()),
            'previous_key_ids' => array_values($servers->filter($this->rotate->hasPreviousKey(...))->reject($this->rotate->isRemovalBlocked(...))->modelKeys()),
            'shared_key_servers' => array_values($servers->filter($this->rotate->usesSharedKey(...))
                ->map(fn (Server $server): array => ['id' => $server->id, 'name' => $server->name])->all()),
        ];
    }

    public function providerLabel(Server $server): string
    {
        return config("server-provider.providers.{$server->provider}.label") ?: $server->provider;
    }

    /**
     * @return ?array{id: int, name: string, project: string, can_view: bool}
     */
    private function heldBy(?string $reason, User $user): ?array
    {
        if ($reason === null || preg_match('/#(\d+)/', $reason, $match) !== 1) {
            return null;
        }

        $server = Server::query()->with('project')->find((int) $match[1]);

        return $server === null ? null : [
            'id' => $server->id,
            'name' => $server->name,
            'project' => $server->project->name,
            'can_view' => $user->can('view', $server),
        ];
    }
}
