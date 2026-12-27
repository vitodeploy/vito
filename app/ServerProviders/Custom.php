<?php

namespace App\ServerProviders;

use App\Exceptions\ServerProviderError;
use App\Exceptions\SSHError;
use App\Models\Server;
use App\ValidationRules\RestrictedIPAddressesRule;
use Throwable;

class Custom extends AbstractProvider
{
    public static function id(): string
    {
        return 'custom';
    }

    public function createRules(array $input): array
    {
        return [
            'ip' => [
                'required',
                'ip',
                new RestrictedIPAddressesRule,
            ],
            'port' => [
                'required',
                'numeric',
                'min:1',
                'max:65535',
            ],
        ];
    }

    public function credentialValidationRules(array $input): array
    {
        return [];
    }

    public function credentialData(array $input): array
    {
        return [];
    }

    public function data(array $input): array
    {
        return [];
    }

    public function connect(array $credentials): bool
    {
        return true;
    }

    public function plans(?string $region): array
    {
        return [];
    }

    public function regions(): array
    {
        return [];
    }

    /**
     * The comment that marks a key as the server's own.
     */
    public static function keyComment(Server $server): string
    {
        return 'vito-server-'.$server->id;
    }

    public function generateKeyPair(): void
    {
        $this->server->deleteSshKeyFiles();
        parent::generateKeyPair();
        $key = $this->server->sshKey();
        generate_public_key($key['private_key_path'], $key['public_key_path'], self::keyComment($this->server));
    }

    /**
     * @throws ServerProviderError
     * @throws SSHError
     */
    public function create(): void
    {
        $this->generateKeyPair();

        $ssh = $this->server->ssh('root')->usingKey(storage_path(config('core.ssh_private_key_name')));
        $sharedKey = $ssh->publicKey();

        try {
            $ssh->connect();
        } catch (Throwable) {
            throw new ServerProviderError('Cannot connect to server. Reload the page and make sure you have copied the public key it shows.');
        }

        $output = $ssh->exec(view('ssh.os.check-unmanaged', ['user' => config('core.ssh_user')]));
        if (str_contains($output, 'vito_managed_host')) {
            throw new ServerProviderError('You cannot perform this action on Vito\'s server itself.');
        }
        if (str_contains($output, 'vito_managed_server')) {
            throw new ServerProviderError('This server was already set up by Vito. Reinstall its operating system to add it again.');
        }

        $ssh->exec(view('ssh.os.deploy-ssh-key', ['key' => $this->server->sshKey()['public_key']]));

        try {
            $this->server->ssh('root')->connect();
        } catch (Throwable) {
            throw new ServerProviderError('Cannot connect to server with its own SSH key.');
        }

        $this->server->os()->deleteSSHKey($sharedKey, 'root');
    }

    public function isRunning(): bool
    {
        return true;
    }

    public function delete(): void {}
}
