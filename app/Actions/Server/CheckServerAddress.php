<?php

namespace App\Actions\Server;

use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class CheckServerAddress
{
    /**
     * @throws ValidationException
     */
    public function ensureCanMove(Server $server, string $ip, int $port, ?User $editor): void
    {
        if ($ip === $server->ip && $port === $server->port) {
            return;
        }

        $rotate = app(RotateServerKey::class);
        if (($rotate->usesSharedKey($server) || $rotate->isHalfSwitched($server)) && ! $editor?->can('moveUnrotated', $server)) {
            throw ValidationException::withMessages([
                'ip' => 'Vito has not replaced the SSH key of this server yet. Ask an instance admin to change the address.',
            ]);
        }

        $this->ensureFree($ip, $port, $server);
    }

    /**
     * @throws ValidationException
     */
    public function ensureFree(string $ip, int $port, ?Server $ignore = null): void
    {
        if ($this->findOwner($ip, $port, $ignore)) {
            throw ValidationException::withMessages([
                'ip' => 'This address and port already belong to a server in this Vito instance.',
            ]);
        }
    }

    public function findOwner(string $ip, int $port, ?Server $ignore = null): ?Server
    {
        $address = $this->normalize($ip);

        return $address === null ? null : Server::query()
            ->where('port', $port)
            ->when($ignore, fn (Builder $query) => $query->whereKeyNot($ignore->id))
            ->get()
            ->first(fn (Server $server): bool => $this->normalize((string) $server->ip) === $address);
    }

    private function normalize(string $ip): ?string
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return null;
        }

        return str_starts_with($address, str_repeat("\0", 10)."\xff\xff") ? substr($address, 12) : $address;
    }
}
