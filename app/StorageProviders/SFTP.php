<?php

namespace App\StorageProviders;

use App\DTOs\DynamicField;
use App\Facades\SFTP as SFTPFacade;
use App\Facades\SSH;
use App\Models\BackupFile;
use App\Models\Server;
use App\SSH\Storage\Storage;
use Closure;
use GuzzleHttp\Psr7\UriResolver;
use phpseclib3\Exception\UnableToConnectException;

class SFTP extends AbstractStorageProvider
{
    public static function id(): string
    {
        return 'sftp';
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(): array
    {
        return [
            'host' => 'required',
            'port' => [
                'required',
                'integer',
                'min:1',
                'max:65535',
            ],
            'path' => 'required',
            'username' => 'required',
            'password' => 'required',
        ];
    }

    public function credentialData(array $input): array
    {
        return [
            'host' => $input['host'],
            'port' => $input['port'],
            'path' => $input['path'],
            'username' => $input['username'],
            'password' => $input['password'],
        ];
    }

    public static function editFields(): array
    {
        return [
            DynamicField::make('host')
                ->text()
                ->label('Host'),
            DynamicField::make('port')
                ->text()
                ->label('Port'),
            DynamicField::make('path')
                ->text()
                ->label('Path'),
            DynamicField::make('username')
                ->text()
                ->label('Username'),
            DynamicField::make('password')
                ->passwordWithToggle()
                ->label('Password')
                ->description('Leave empty to keep the current password. Required when changing the host or port.'),
        ];
    }

    protected function editableFields(): array
    {
        return ['host', 'port', 'path', 'username'];
    }

    protected function secretFields(): array
    {
        return ['password'];
    }

    protected function secretDestinationFields(): array
    {
        return ['host', 'port'];
    }

    public function connect(array $credentials): bool
    {
        return $this->reach($credentials, SFTPFacade::connect(...));
    }

    public function download(BackupFile $backupFile): array
    {
        $ssh = $this->reach($this->storageProvider->credentials, SSH::connectToSftp(...));

        $path = rawurldecode(UriResolver::removeDotSegments('/'.$backupFile->path()));
        $path = str_starts_with($path, '/~/') ? ltrim(substr($path, 3), '/') : '/'.ltrim($path, '/');

        return $this->sftpDownload($ssh, $path);
    }

    public function ssh(Server $server): Storage
    {
        return new \App\SSH\Storage\SFTP($server, $this->storageProvider);
    }

    /**
     * Tries the next address only when there is no connection, so that a wrong password is sent once.
     *
     * @template T
     *
     * @param  array<string, mixed>  $credentials
     * @param  Closure(string, int, string, string): T  $connect
     * @return T
     */
    private function reach(array $credentials, Closure $connect): mixed
    {
        $port = (int) $credentials['port'];
        $addresses = $this->outboundAddress()->resolve($credentials['host'], $port);
        $deadline = now()->addSeconds(self::FALLBACK_SECONDS);

        foreach ($addresses as $address) {
            try {
                return $connect($address, $port, $credentials['username'], $credentials['password']);
            } catch (UnableToConnectException $e) {
                $failure = $e;
                if (now()->gte($deadline)) {
                    break;
                }
            }
        }

        throw $failure;
    }
}
