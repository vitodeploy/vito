<?php

namespace App\Actions\Server;

use App\Enums\ServerStatus;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\Server;
use App\ServerProviders\Custom;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;

class RotateServerKey
{
    private const ATTENTION_CACHE_KEY = 'servers-needing-key-attention';

    public function __construct(private CheckServerAddress $checkAddress) {}

    /**
     * Counts the custom servers whose key rotation does not finish without an admin.
     */
    public function countNeedingAttention(): int
    {
        return Cache::remember(self::ATTENTION_CACHE_KEY, 60, fn (): int => Server::query()
            ->where('provider', Custom::id())
            ->where('status', '!=', ServerStatus::INSTALLING)
            ->get()
            ->filter(fn (Server $server): bool => $this->hasPreviousKey($server) || ($this->isPending($server) && ! $this->isWaiting($server)))
            ->count());
    }

    public function isReachable(Server $server): bool
    {
        return in_array($server->status, [ServerStatus::READY, ServerStatus::UPDATING], true);
    }

    private function isWaiting(Server $server): bool
    {
        return $this->isReachable($server) && $this->heldReason($server) === null && $this->lastError($server) === null;
    }

    /**
     * Whether the server still logs in with a key that was not created for it.
     */
    public function isPending(Server $server): bool
    {
        $key = $server->sshKey();

        return $server->provider === Custom::id()
            && File::exists($key['private_key_path'])
            && (File::exists($key['next_private_key_path'])
                || ! str_ends_with($key['public_key'], ' '.Custom::keyComment($server)));
    }

    public function hasPreviousKey(Server $server): bool
    {
        return ! $this->isPending($server) && File::exists($server->sshKey()['previous_public_key_path']);
    }

    public function heldReason(Server $server): ?string
    {
        return $server->feature_data['key_rotation']['held'] ?? null;
    }

    public function lastError(Server $server): ?string
    {
        return $server->feature_data['key_rotation']['error'] ?? null;
    }

    /**
     * Gives the server its own key and leaves the previous one on it.
     *
     * @throws SSHError
     */
    public function rotate(Server $server, bool $force = false): void
    {
        if (! $this->isPending($server) || $server->status === ServerStatus::INSTALLING) {
            return;
        }

        $access = $this->inspect($server);

        if (! $force && ($reason = $this->reasonToHold($server, $access))) {
            $this->remember($server, ['held' => $reason]);

            return;
        }

        $key = $server->sshKey();
        if (! File::exists($key['next_private_key_path'])) {
            File::delete($key['next_public_key_path']);
            generate_key_pair($key['next_private_key_path']);
        }
        generate_public_key($key['next_private_key_path'], $key['next_public_key_path'], Custom::keyComment($server));
        $next = trim(File::get($key['next_public_key_path']));
        if ($this->material($next) === '') {
            File::delete([$key['next_private_key_path'], $key['next_public_key_path']]);
            throw new RuntimeException('Could not create the new SSH key.');
        }

        $this->deploy($server, $next, $access['users']);
        $server->ssh()->usingKey($key['next_private_key_path'])->connect();

        generate_public_key($key['private_key_path'], $key['previous_public_key_path']);
        $this->ensureDifferent(File::get($key['previous_public_key_path']), $next);
        $this->move($key['next_public_key_path'], $key['public_key_path']);
        $this->move($key['next_private_key_path'], $key['private_key_path']);

        $this->deploy($server, $next, $this->inspect($server)['users']);
        $this->remember($server, null);
    }

    /**
     * Removes the previous key from a server that already uses its own key.
     *
     * @throws SSHError
     */
    public function finish(Server $server): void
    {
        if (! $this->hasPreviousKey($server)) {
            return;
        }

        $key = $server->sshKey();
        $previous = trim(File::get($key['previous_public_key_path']));
        $this->ensureDifferent($previous, $key['public_key']);
        $users = $this->inspect($server)['users'];

        $this->deploy($server, $key['public_key'], $users);
        foreach ($users as $user) {
            $this->changeKeys($user, fn () => $server->os()->deleteSSHKey($previous, $user));
        }
        $server->ssh()->connect();

        File::delete($key['previous_public_key_path']);
        $this->remember($server, null);
    }

    /**
     * @param  ?array{held?: string, error?: string}  $result
     */
    public function remember(Server $server, ?array $result): void
    {
        $server->withPackageUpdatesLock(fn () => $result === null
            ? $server->jsonForget('feature_data', 'key_rotation')
            : $server->jsonUpdate('feature_data', 'key_rotation', $result));
        Cache::forget(self::ATTENTION_CACHE_KEY);
    }

    /**
     * @return array{identity: string, authorized: list<string>, users: list<string>}
     *
     * @throws SSHError
     */
    private function inspect(Server $server): array
    {
        $users = $server->getSshUsers();
        $output = $server->ssh()->exec(view('ssh.os.inspect-ssh-access', ['users' => $users]));

        preg_match_all('/^(identity|authorized|user): (.*)$/m', $output, $matches, PREG_SET_ORDER);
        $found = collect($matches)->groupBy(fn (array $match): string => $match[1])
            ->map(fn ($lines) => $lines->map(fn (array $match): string => trim($match[2])));

        return [
            'identity' => $this->material($found->get('identity')?->first() ?? ''),
            'authorized' => $found->get('authorized', collect())->map($this->material(...))->filter()->values()->all(),
            'users' => array_values(array_intersect($users, $found->get('user', collect())->all())),
        ];
    }

    /**
     * @param  array{identity: string, authorized: list<string>, users: list<string>}  $access
     */
    private function reasonToHold(Server $server, array $access): ?string
    {
        if ($other = $this->checkAddress->findOwner($server->ip, $server->port, $server)) {
            return "Server #{$other->id} has the same address and port.";
        }

        $other = Server::query()->whereKeyNot($server->id)->get()->first(
            fn (Server $other): bool => ! $this->isPending($other)
                && in_array($this->material($other->sshKey()['public_key']), $access['authorized'], true)
        );
        if ($other) {
            return "The machine already has the key of server #{$other->id}.";
        }

        return $access['identity'] === '' || $access['identity'] !== $this->material((string) $server->public_key)
            ? 'The public key on the machine is not the one Vito stored when it installed the server.'
            : null;
    }

    /**
     * @param  list<string>  $users
     *
     * @throws SSHError
     */
    private function deploy(Server $server, string $publicKey, array $users): void
    {
        if (! in_array($server->getSshUser(), $users, true)) {
            throw new RuntimeException('Could not read the users of the server.');
        }

        foreach ($users as $user) {
            $this->changeKeys($user, fn () => $server->os()->deploySSHKey($publicKey, $user));
        }
    }

    /**
     * @param  Closure(): void  $change
     *
     * @throws SSHError
     */
    private function changeKeys(string $user, Closure $change): void
    {
        try {
            $change();
        } catch (SSHCommandError $e) {
            throw new SSHCommandError("Could not change the SSH keys of the user {$user}. Check its home folder.", previous: $e, log: $e->getLog());
        }
    }

    private function ensureDifferent(string $previous, string $next): void
    {
        if (in_array($this->material($previous), ['', $this->material($next)], true)) {
            throw new RuntimeException('Could not tell the previous SSH key from the new one.');
        }
    }

    private function move(string $from, string $to): void
    {
        if (! rename($from, $to)) {
            throw new RuntimeException('Could not store the new SSH key.');
        }
    }

    private function material(string $publicKey): string
    {
        return preg_match('/AAAA[A-Za-z0-9+\/]+={0,3}/', $publicKey, $match) === 1 ? $match[0] : '';
    }
}
