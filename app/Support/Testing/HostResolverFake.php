<?php

namespace App\Support\Testing;

use App\Support\HostResolver;

class HostResolverFake extends HostResolver
{
    /**
     * @param  array<string, list<string>>  $hosts
     * @param  list<string>  $own
     */
    public function __construct(public array $hosts = [], public array $own = ['192.168.50.10']) {}

    public function addresses(string $host): array
    {
        return $this->hosts[$host] ?? match (true) {
            str_ends_with($host, '.invalid') => [],
            $host === 'localhost', filter_var($host, FILTER_VALIDATE_INT) !== false => gethostbynamel($host) ?: [],
            default => ['93.184.216.34'],
        };
    }

    public function ownAddresses(): array
    {
        return $this->own;
    }
}
