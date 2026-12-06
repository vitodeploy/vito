<?php

namespace App\SSH\Storage;

use App\Models\Server;
use App\Models\StorageProvider;

abstract class AbstractStorage implements Storage
{
    public function __construct(protected Server $server, protected StorageProvider $storageProvider) {}

    protected function url(string $scheme, string $path): string
    {
        $credentials = $this->storageProvider->credentials;

        return $scheme.'://'.$credentials['host'].':'.$credentials['port'].'/'.str_replace('%25', '%', implode('/', array_map(rawurlencode(...), explode('/', $path))));
    }
}
