<?php

namespace App\Actions\Server;

use App\Actions\Bootstrap\GetBootstrap;
use App\DTOs\SocketEventDTO;
use App\Events\SocketEvent;
use Illuminate\Support\Facades\File;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use RuntimeException;

class GenerateInstanceKey
{
    private const COMMENT = 'vito-instance';

    /**
     * Creates the instance key once. The comment of the public key tells it apart from keys made before version 4.4.0.
     */
    public function ensure(): bool
    {
        return $this->locked(function (): bool {
            if ($this->isCurrent()) {
                return false;
            }

            $this->replace();

            return true;
        });
    }

    public function generate(): void
    {
        $this->locked($this->replace(...));
    }

    private function isCurrent(): bool
    {
        if (! File::exists($this->privateKeyPath()) || ! File::exists($this->publicKeyPath())) {
            return false;
        }

        $publicKey = trim(File::get($this->publicKeyPath()));

        try {
            /** @var PrivateKey $privateKey */
            $privateKey = PublicKeyLoader::loadPrivateKey(File::get($this->privateKeyPath()));
        } catch (NoKeyLoadedException) {
            return false;
        }

        return str_ends_with($publicKey, ' '.self::COMMENT)
            && explode(' ', $publicKey)[1] === explode(' ', $privateKey->getPublicKey()->toString('OpenSSH'))[1];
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

    private function publicKeyPath(): string
    {
        return storage_path(config('core.ssh_public_key_name'));
    }
}
