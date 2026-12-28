<?php

namespace App\Support\Testing;

use phpseclib3\Exception\UnableToConnectException;
use PHPUnit\Framework\Assert;

class SFTPFake
{
    /**
     * @var array<array{host: string, port: int, username: string}>
     */
    protected array $connections = [];

    /**
     * @var array<string>
     */
    public array $unreachable = [];

    public bool $loginSucceeds = true;

    public function connect(string $host, int $port, string $username, string $password): bool
    {
        $this->connections[] = ['host' => $host, 'port' => $port, 'username' => $username];
        throw_if(in_array($host, $this->unreachable, true), UnableToConnectException::class);

        return $this->loginSucceeds;
    }

    public function assertConnected(string $host): void
    {
        if ($this->connections === []) {
            Assert::fail('No SFTP connections are made');
        }
        $connected = false;
        foreach ($this->connections as $connection) {
            if ($connection['host'] === $host) {
                $connected = true;
                break;
            }
        }
        if (! $connected) {
            Assert::fail('The expected host is not connected');
        }
    }

    public function assertNotConnected(): void
    {
        Assert::assertSame([], $this->connections, 'Unexpected connections were made');
    }
}
