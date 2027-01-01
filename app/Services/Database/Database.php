<?php

namespace App\Services\Database;

use App\Models\BackupFile;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Services\ServiceInterface;

interface Database extends ServiceInterface
{
    public function usesHost(): bool;

    public function usesCharsets(): bool;

    public function hasUnlistedGrants(): bool;

    /**
     * The database names and usernames that belong to the engine itself.
     *
     * @return array<int, string>
     */
    public function reservedNames(): array;

    public function databaseUserExists(Server $server, string $username, string $host, ?DatabaseUser $ignore = null): bool;

    public function create(string $name, string $charset, string $collation): void;

    public function delete(string $name): void;

    public function createUser(string $username, string $password, string $host): void;

    public function updateUser(string $username, string $host, ?string $newPassword = null, ?string $newHost = null): void;

    public function deleteUser(string $username, string $host): void;

    /**
     * The databases of the list that the server would refuse to grant access to.
     *
     * @param  array<string>  $databases
     * @return array<string>
     */
    public function ungrantableDatabases(array $databases): array;

    /**
     * @param  array<string>  $databases
     */
    public function link(string $username, string $host, array $databases, string $permission = 'admin'): void;

    public function unlink(string $username, string $host): void;

    public function runBackup(BackupFile $backupFile): void;

    public function restoreBackup(BackupFile $backupFile, string $database): void;

    /**
     * @return array<string, mixed>
     */
    public function getCharsets(): array;

    public function defaultCharset(): string;

    public function defaultCollation(string $charset): string;

    /**
     * @return array<int, array<?string>>
     */
    public function getDatabases(): array;

    /**
     * @return array<int, array{0: string, 1: string, 2: array<int, string>, 3?: string}>
     */
    public function getUsers(): array;
}
