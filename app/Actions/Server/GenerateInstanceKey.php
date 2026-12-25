<?php

namespace App\Actions\Server;

use App\Actions\Bootstrap\GetBootstrap;
use App\DTOs\SocketEventDTO;
use App\Events\SocketEvent;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use RuntimeException;

class GenerateInstanceKey
{
    /**
     * Records in the storage directory, and in exports, that this instance already has a key of version 4.4.0 or later.
     */
    public const MARKER = 'app/ssh-key-replaced';

    private const COMMENT = 'vito-instance';

    /**
     * Replaces a key made before version 4.4.0 once. After that, the private key stays as it is, also when an admin changed
     * it, and only a public key that does not belong to it is written again. The comment of the public key covers a run that
     * stopped before it left the marker.
     */
    public function ensure(): bool
    {
        return $this->locked(function (): bool {
            foreach (array_filter([$this->privateKeyPath(), $this->previousPrivateKeyPath()], File::exists(...)) as $path) {
                @chmod($path, 0600);
            }

            if (File::exists($this->privateKeyPath()) && File::exists(storage_path(self::MARKER))) {
                return $this->repairPublicKey();
            }

            if ($this->isPair() && str_ends_with(trim(File::get($this->publicKeyPath())), ' '.self::COMMENT)) {
                $this->mark();

                return false;
            }

            $this->keepPrevious();
            $this->replace();

            return true;
        });
    }

    public function generate(): void
    {
        $this->locked($this->replace(...));
    }

    /**
     * An imported key brings its own record. Without one, "ensure" checks again whether the key has to be replaced.
     */
    public function restoreMarker(bool $present): void
    {
        $present ? $this->mark() : File::delete(storage_path(self::MARKER));
    }

    private function isPair(): bool
    {
        $publicKey = $this->publicKeyOfPrivateKey();

        return $publicKey !== null
            && File::exists($this->publicKeyPath())
            && (explode(' ', trim(File::get($this->publicKeyPath())))[1] ?? null) === explode(' ', $publicKey)[1];
    }

    private function publicKeyOfPrivateKey(): ?string
    {
        if (! File::exists($this->privateKeyPath())) {
            return null;
        }

        try {
            /** @var PrivateKey $privateKey */
            $privateKey = PublicKeyLoader::loadPrivateKey(File::get($this->privateKeyPath()));
        } catch (NoKeyLoadedException) {
            return null;
        }

        return $privateKey->getPublicKey()->toString('OpenSSH', ['comment' => self::COMMENT]);
    }

    private function repairPublicKey(): bool
    {
        $publicKey = $this->publicKeyOfPrivateKey();
        if ($publicKey === null || $this->isPair()) {
            return false;
        }

        File::replace($this->publicKeyPath(), $publicKey."\n", 0644);
        $this->announce();

        return true;
    }

    /**
     * Keeps the private key that is replaced. An interrupted replacement leaves two files that do not belong together, and
     * then the key kept by the first run is the right one.
     */
    private function keepPrevious(): void
    {
        $previous = $this->previousPrivateKeyPath();
        if (! File::exists($this->privateKeyPath()) || (File::exists($previous) && ! $this->isPair())) {
            return;
        }

        touch($previous);
        chmod($previous, 0600);
        if (! copy($this->privateKeyPath(), $previous)) {
            throw new RuntimeException('Could not keep the previous SSH key of the instance.');
        }
        @chown($previous, (int) fileowner(storage_path()));
        Log::info('Vito replaces the SSH key of the instance once and keeps the previous private key.');
    }

    private function mark(): void
    {
        touch(storage_path(self::MARKER));
        @chown(storage_path(self::MARKER), (int) fileowner(storage_path()));
    }

    private function replace(): void
    {
        $privateKey = dirname($this->privateKeyPath()).'/new-'.basename($this->privateKeyPath());
        $publicKey = dirname($this->publicKeyPath()).'/new-'.basename($this->publicKeyPath());

        File::delete([$privateKey, $privateKey.'.pub', $publicKey]);
        generate_key_pair($privateKey);
        File::delete($privateKey.'.pub');
        generate_public_key($privateKey, $publicKey, self::COMMENT);
        chmod($privateKey, 0600);
        if (! str_starts_with(File::get($publicKey), 'ssh-')) {
            throw new RuntimeException('Could not create the SSH key of the instance.');
        }

        foreach ([$privateKey => $this->privateKeyPath(), $publicKey => $this->publicKeyPath()] as $from => $to) {
            @chown($from, (int) fileowner(storage_path()));
            if (! rename($from, $to)) {
                throw new RuntimeException('Could not store the SSH key of the instance.');
            }
        }

        $this->mark();
        $this->announce();
    }

    private function announce(): void
    {
        GetBootstrap::forgetVersion();
        SocketEvent::dispatch(new SocketEventDTO(0, 'bootstrap.invalidated', []));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function locked(callable $callback): mixed
    {
        $path = storage_path('app/ssh-key.lock');
        $lock = fopen($path, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock the SSH key of the instance.');
        }
        @chown($path, (int) fileowner(storage_path()));

        try {
            return $callback();
        } finally {
            fclose($lock);
        }
    }

    private function privateKeyPath(): string
    {
        return storage_path(config('core.ssh_private_key_name'));
    }

    private function previousPrivateKeyPath(): string
    {
        return dirname($this->privateKeyPath()).'/previous-'.basename($this->privateKeyPath());
    }

    private function publicKeyPath(): string
    {
        return storage_path(config('core.ssh_public_key_name'));
    }
}
