<?php

namespace App\SSH\Storage;

use App\Exceptions\SSHError;
use App\Exceptions\StorageFileNotFound;
use App\Models\Server;
use App\Models\StorageProvider;
use Illuminate\Contracts\View\View;

abstract class AbstractStorage implements Storage
{
    public function __construct(protected Server $server, protected StorageProvider $storageProvider) {}

    /**
     * Turns a refused deletion into a StorageFileNotFound when the storage
     * says that the file isn't there.
     *
     * @throws SSHError
     */
    protected function deletionError(SSHError $error, View $checkFile): SSHError
    {
        try {
            $missing = str_contains($this->server->ssh()->exec($checkFile, 'check-storage-file'), 'vito-storage-file-not-found');
        } catch (SSHError) {
            return $error;
        }

        return $missing ? new StorageFileNotFound('The file does not exist in the storage', log: $error->getLog()) : $error;
    }

    protected function url(string $scheme, string $path): string
    {
        $credentials = $this->storageProvider->credentials;

        return $scheme.'://'.$credentials['host'].':'.$credentials['port'].'/'.str_replace('%25', '%', implode('/', array_map(rawurlencode(...), explode('/', $path))));
    }
}
