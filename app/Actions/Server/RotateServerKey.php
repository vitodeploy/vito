<?php

namespace App\Actions\Server;

use App\Enums\ServerKeyState;
use App\Enums\ServerStatus;
use App\Exceptions\SSHAuthenticationError;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHConnectionError;
use App\Exceptions\SSHError;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\Server;
use App\ServerProviders\Custom;
use Closure;
use ErrorException;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use RuntimeException;

/**
 * @phpstan-type KeyRotationState array{
 *     held?: ?string,
 *     error?: ?string,
 *     requested?: ?true,
 *     remove_previous_after?: ?int,
 *     rotated_at?: ?string,
 *     remove_previous_at?: ?string,
 *     schedule?: ?array{days: int, remove_previous_after: int},
 * }
 */
class RotateServerKey
{
    private const ATTENTION_CACHE_KEY = 'servers-needing-key-attention';

    private const SAME_KEY = 'Vito could not tell the previous SSH key from the new one, so the previous key was kept.';

    public function __construct(private CheckServerAddress $checkAddress) {}

    /**
     * Counts the servers whose key does not get in order without an admin.
     */
    public function countNeedingAttention(): int
    {
        return Cache::remember(self::ATTENTION_CACHE_KEY, 60, fn (): int => Server::query()
            ->get()
            ->filter($this->needsAttention(...))
            ->count());
    }

    public function needsAttention(Server $server): bool
    {
        if ($server->status === ServerStatus::INSTALLING) {
            return false;
        }

        return ($this->isPending($server) && ! $this->isWaiting($server))
            || ($this->hasPreviousKey($server) && ($this->removesPreviousAt($server) === null || $this->lastError($server) !== null))
            || ($this->isRemovalDue($server) && ! $this->isReachable($server));
    }

    public function state(Server $server): ServerKeyState
    {
        $pending = $this->isPending($server);

        return match (true) {
            $server->status === ServerStatus::INSTALLING => ServerKeyState::INSTALLING,
            ! File::exists($server->sshKey()['private_key_path']) => ServerKeyState::KEY_MISSING,
            $pending && $server->status === ServerStatus::INSTALLATION_FAILED => ServerKeyState::INSTALLATION_FAILED,
            $pending && $this->heldReason($server) !== null => ServerKeyState::HELD,
            ! $this->isReachable($server) && ($pending || $this->isRotationDue($server)) => ServerKeyState::OFFLINE,
            $pending && $this->lastError($server) !== null => ServerKeyState::FAILED,
            $pending => ServerKeyState::WAITING,
            $this->hasPreviousKey($server) => ServerKeyState::PREVIOUS_KEY,
            $this->rotatedAt($server) === null => ServerKeyState::NEVER_ROTATED,
            default => ServerKeyState::UP_TO_DATE,
        };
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
    public function usesSharedKey(Server $server): bool
    {
        $key = $server->sshKey();

        return $server->provider === Custom::id()
            && File::exists($key['private_key_path'])
            && ! str_ends_with($key['public_key'], ' '.Custom::keyComment($server));
    }

    /**
     * Whether a custom server already has its new public key file but still logs in with the key before it.
     */
    public function isHalfSwitched(Server $server): bool
    {
        $key = $server->sshKey();

        try {
            return $server->provider === Custom::id()
                && File::exists($key['private_key_path'])
                && $this->material($this->publicKeyInUse($key['private_key_path'])) !== $this->material((string) $this->storedKey($server));
        } catch (ErrorException|FileNotFoundException|NoKeyLoadedException) {
            return false;
        }
    }

    /**
     * Whether the server waits for a new key.
     */
    public function isPending(Server $server): bool
    {
        $key = $server->sshKey();

        return File::exists($key['private_key_path'])
            && (($this->stored($server)['requested'] ?? false)
                || File::exists($key['next_private_key_path'])
                || $this->usesSharedKey($server));
    }

    public function hasPreviousKey(Server $server): bool
    {
        $key = $server->sshKey();

        return File::exists($key['private_key_path'])
            && File::exists($key['previous_public_key_path'])
            && ! File::exists($key['next_private_key_path'])
            && ! $this->usesSharedKey($server);
    }

    /**
     * Whether the key files stop the removal of the previous key until the key is rotated again.
     */
    public function isRemovalBlocked(Server $server): bool
    {
        try {
            return $this->hasPreviousKey($server) && $this->removalBlocker($server) !== null;
        } catch (ErrorException|FileNotFoundException|NoKeyLoadedException) {
            return false;
        }
    }

    public function heldReason(Server $server): ?string
    {
        return $this->stored($server)['held'] ?? null;
    }

    public function lastError(Server $server): ?string
    {
        return $this->stored($server)['error'] ?? null;
    }

    public function rotatedAt(Server $server): ?string
    {
        return $this->stored($server)['rotated_at'] ?? null;
    }

    public function removesPreviousAt(Server $server): ?string
    {
        return $this->stored($server)['remove_previous_at'] ?? null;
    }

    public function isRemovalDue(Server $server): bool
    {
        $removeAt = $this->removesPreviousAt($server);

        return $removeAt !== null && $this->hasPreviousKey($server) && ! Carbon::parse($removeAt)->isFuture();
    }

    /**
     * @return ?array{days: int, remove_previous_after: int}
     */
    public function schedule(Server $server): ?array
    {
        return $this->stored($server)['schedule'] ?? null;
    }

    public function keyCreatedAt(Server $server): ?Carbon
    {
        if ($rotatedAt = $this->rotatedAt($server)) {
            return Carbon::parse($rotatedAt);
        }

        $path = $server->sshKey()['private_key_path'];

        return File::exists($path) ? Carbon::createFromTimestamp(File::lastModified($path)) : null;
    }

    public function nextRotationAt(Server $server): ?Carbon
    {
        $schedule = $this->schedule($server);

        return $schedule === null ? null : $this->keyCreatedAt($server)?->addDays($schedule['days']);
    }

    public function isRotationDue(Server $server): bool
    {
        return $this->nextRotationAt($server)?->isPast() === true
            && File::exists($server->sshKey()['private_key_path'])
            && ! $this->isPending($server);
    }

    /**
     * @param  KeyRotationState|Closure(KeyRotationState): KeyRotationState  $changes
     */
    public function start(Server $server, array|Closure $changes = [], bool $force = false): void
    {
        $this->remember($server, fn (array $state): array => ['held' => null, 'error' => null, 'requested' => true, ...value($changes, $state)]);
        dispatch(new RotateServerKeyJob($server, force: $force))->onQueue('ssh');
    }

    /**
     * Starts the rotation that the schedule asks for, unless it stopped being due.
     */
    public function startDue(Server $server): void
    {
        $due = false;
        $this->remember($server, function (array $state) use ($server, &$due): array {
            $due = $this->isRotationDue($server);

            return $due
                ? ['held' => null, 'error' => null, 'requested' => true, 'remove_previous_after' => $state['schedule']['remove_previous_after'] ?? null]
                : [];
        });

        if ($due) {
            dispatch(new RotateServerKeyJob($server))->onQueue('ssh');
        }
    }

    /**
     * Whether the previous key is due and no rotation that can run is about to decide on it again.
     */
    public function isAutomaticRemovalDue(Server $server): bool
    {
        return $this->isRemovalDue($server) && ! ($this->isPending($server) && $this->heldReason($server) === null);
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
            $this->remember($server, ['held' => $reason, 'error' => null]);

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

        $this->keepPrevious($key['previous_public_key_path'], $server->ssh()->publicKey(), $next);
        $stored = (string) $this->storedKey($server);
        if ($this->isDifferent($stored, $next)) {
            $this->keepPrevious($key['previous_public_key_path'], $stored, $next);
        }
        $this->move($key['next_public_key_path'], $key['public_key_path']);
        $this->move($key['next_private_key_path'], $key['private_key_path']);

        $this->remember($server, fn (array $state): array => [
            'held' => null,
            'error' => null,
            'requested' => null,
            'remove_previous_after' => null,
            'rotated_at' => now()->toISOString(),
            'remove_previous_at' => isset($state['remove_previous_after']) ? now()->addHours($state['remove_previous_after'])->toISOString() : null,
        ]);

        $this->deploy($server, $next, $this->inspect($server)['users']);
    }

    /**
     * Removes every previous key from a server that already uses its own key.
     *
     * @throws SSHError
     */
    public function finish(Server $server): void
    {
        if (! $this->hasPreviousKey($server)) {
            return;
        }

        $key = $server->sshKey();
        $previous = $this->previousKeys($key['previous_public_key_path']);
        if ($reason = $this->removalBlocker($server)) {
            throw new RuntimeException($reason);
        }
        $this->ensureCanLogIn($server);
        $access = $this->inspect($server);

        $stored = (string) $this->storedKey($server);
        $this->deploy($server, str_starts_with($key['public_key'], $stored) ? $key['public_key'] : $stored, $access['users']);
        foreach ([...$access['users'], ...$access['provider_users']] as $user) {
            foreach ($previous as $line) {
                $this->changeKeys($user, fn () => $server->os()->deleteSSHKey($line, $user));
            }
        }
        $server->ssh()->connect();

        File::delete($key['previous_public_key_path']);
        $this->remember($server, ['remove_previous_at' => null, ...($this->isPending($server) ? [] : ['error' => null])]);
    }

    /**
     * Sets the given keys, removes those given as null and leaves the others alone.
     *
     * @param  KeyRotationState|Closure(KeyRotationState): KeyRotationState  $changes  A closure gets the latest stored state.
     */
    public function remember(Server $server, array|Closure $changes): void
    {
        $server->withPackageUpdatesLock(function () use ($server, $changes): void {
            $stored = $this->stored($server);
            $state = array_filter([...$stored, ...value($changes, $stored)], fn (mixed $value): bool => $value !== null);

            $state === []
                ? $server->jsonForget('feature_data', 'key_rotation')
                : $server->jsonUpdate('feature_data', 'key_rotation', $state);
        });
        Cache::forget(self::ATTENTION_CACHE_KEY);
    }

    /**
     * @return KeyRotationState
     */
    private function stored(Server $server): array
    {
        return $server->feature_data['key_rotation'] ?? [];
    }

    /**
     * @return array{identity: string, authorized: list<string>, users: list<string>, provider_users: list<string>}
     *
     * @throws SSHError
     */
    private function inspect(Server $server): array
    {
        $users = $server->getSshUsers();
        $provider = config("server-provider.providers.{$server->provider}") ?? [];
        $providerUsers = array_diff(
            array_unique(array_filter([$provider['default_user'] ?? null, $provider['debian_default_user'] ?? null])),
            $users,
        );
        $output = $server->ssh()->exec(view('ssh.os.inspect-ssh-access', ['users' => [...$users, ...$providerUsers]]));

        preg_match_all('/^(identity|authorized|user): (.*)$/m', $output, $matches, PREG_SET_ORDER);
        $found = collect($matches)->groupBy(fn (array $match): string => $match[1])
            ->map(fn ($lines) => $lines->map(fn (array $match): string => trim($match[2])));

        return [
            'identity' => $this->material($found->get('identity')?->first() ?? ''),
            'authorized' => $found->get('authorized', collect())->map($this->material(...))->filter()->values()->all(),
            'users' => array_values(array_intersect($users, $found->get('user', collect())->all())),
            'provider_users' => array_values(array_intersect($providerUsers, $found->get('user', collect())->all())),
        ];
    }

    /**
     * @param  array{identity: string, authorized: list<string>, users: list<string>, provider_users: list<string>}  $access
     */
    private function reasonToHold(Server $server, array $access): ?string
    {
        if ($other = $this->checkAddress->findOwner($server->ip, $server->port, $server)) {
            return "Server #{$other->id} has the same address and port.";
        }

        $other = Server::query()->whereKeyNot($server->id)->get()->first(
            fn (Server $other): bool => ! $this->usesSharedKey($other)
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

    private function keepPrevious(string $path, string $current, string $next): void
    {
        if (! $this->isDifferent($current, $next)) {
            throw new RuntimeException(self::SAME_KEY);
        }

        $previous = File::exists($path) ? trim(File::get($path)) : '';
        if (! str_contains($previous, $this->material($current))) {
            File::put($path, trim($previous."\n".$current)."\n");
        }
    }

    /**
     * @throws SSHConnectionError
     */
    private function ensureCanLogIn(Server $server): void
    {
        try {
            $server->ssh()->connect();
        } catch (SSHConnectionError $e) {
            throw new SSHConnectionError($e->getPrevious() instanceof SSHAuthenticationError
                ? 'Vito could not log in with the new SSH key, so the previous key was kept.'
                : 'Vito could not reach the server, so the previous key was kept.', previous: $e);
        }
    }

    private function publicKeyInUse(string $privateKeyPath): string
    {
        return PublicKeyLoader::loadPrivateKey(File::get($privateKeyPath))->getPublicKey()->toString('OpenSSH');
    }

    /**
     * @return list<string>
     */
    private function previousKeys(string $path): array
    {
        return explode("\n", trim(File::get($path)));
    }

    /**
     * Why the key files do not allow the removal of the previous key.
     *
     * @throws FileNotFoundException
     */
    private function removalBlocker(Server $server): ?string
    {
        $key = $server->sshKey();
        $inUse = $this->publicKeyInUse($key['private_key_path']);
        $stored = $this->storedKey($server);
        if ($stored === null) {
            return 'Vito could not read the public key file of this server, so the previous key was kept.';
        }
        if ($this->material($inUse) !== $this->material($stored)) {
            return 'The SSH key files of this server do not match, so the previous key was kept.';
        }

        foreach ($this->previousKeys($key['previous_public_key_path']) as $line) {
            if (! $this->isDifferent($line, $inUse)) {
                return self::SAME_KEY;
            }
        }

        return null;
    }

    private function isDifferent(string $previous, string $next): bool
    {
        return ! in_array($this->material($previous), ['', $this->material($next)], true);
    }

    private function move(string $from, string $to): void
    {
        if (! rename($from, $to)) {
            throw new RuntimeException('Could not store the new SSH key.');
        }
    }

    /**
     * The key in the public key file as "<type> <material>", an empty string without content, or null when it cannot be read.
     */
    private function storedKey(Server $server): ?string
    {
        $path = $server->sshKey()['public_key_path'];
        $text = File::exists($path) ? trim(str_replace(["\xEF\xBB\xBF", "\r\n", "\r"], ['', "\n", "\n"], File::get($path))) : '';
        if ($text === '') {
            return '';
        }

        try {
            $keys = array_unique(array_map($this->plainKey(...), $this->keysIn($text)));
        } catch (NoKeyLoadedException) {
            return null;
        }

        return count($keys) === 1 ? reset($keys) : null;
    }

    /**
     * Finds the keys of an RFC 4716 file or of OpenSSH lines.
     *
     * @return list<string>
     */
    private function keysIn(string $text): array
    {
        if (preg_match('/^---- BEGIN SSH2 PUBLIC KEY ----[ \t]*\n(.+)\n---- END SSH2 PUBLIC KEY ----$/s', $text, $match) === 1) {
            return [(string) preg_replace(['/^[^:\n]+:(?:.*\\\\\n)*.*\n/m', '/\s+/'], '', $match[1])];
        }

        $lines = array_filter(array_map(trim(...), explode("\n", $text)), fn (string $line): bool => $line !== '' && $line[0] !== '#');

        return array_values(array_map(function (string $line): string {
            $unquoted = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '', $line);

            return preg_match('/(?:^|\s)((?:ssh|ecdsa|sk)-\S+\s+\S+)/', $unquoted, $match) === 1 ? $match[1] : '';
        }, $lines));
    }

    /**
     * @throws NoKeyLoadedException
     */
    private function plainKey(string $key): string
    {
        if (preg_match('/^(?:\S+\s+)?AAAA[A-Za-z0-9+\/]+={0,3}$/', $key) !== 1) {
            throw new NoKeyLoadedException('Unable to read key');
        }

        return implode(' ', array_slice(explode(' ', PublicKeyLoader::loadPublicKey($key)->toString('OpenSSH')), 0, 2));
    }

    private function material(string $publicKey): string
    {
        return preg_match('/AAAA[A-Za-z0-9+\/]+={0,3}/', $publicKey, $match) === 1 ? $match[0] : '';
    }
}
