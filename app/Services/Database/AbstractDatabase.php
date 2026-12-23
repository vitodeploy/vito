<?php

namespace App\Services\Database;

use App\Actions\Database\SyncDatabases;
use App\Exceptions\ServiceInstallationFailed;
use App\Exceptions\SSHError;
use App\Models\BackupFile;
use App\Models\DatabaseUser;
use App\Models\EnvironmentAttachment;
use App\Models\Server;
use App\Models\ServerLog;
use App\Services\AbstractService;
use App\SSH\OS\AptSources;
use Closure;
use Illuminate\Contracts\View\View;
use Throwable;

abstract class AbstractDatabase extends AbstractService implements Database
{
    /**
     * @var array<string>
     */
    protected array $systemDbs = [];

    /**
     * @var array<string>
     */
    protected array $systemUsers = [];

    protected string $defaultCharset;

    protected string $separator = "\t";

    protected int $headerLines = 1;

    protected bool $removeLastRow = false;

    protected function getScriptView(string $script): string
    {
        return 'ssh.services.database.'.$this->service->name.'.'.$script;
    }

    public function usesHost(): bool
    {
        return true;
    }

    public function databaseUserExists(Server $server, string $username, string $host, ?DatabaseUser $ignore = null): bool
    {
        return $server->databaseUsers()
            ->where('username', $username)
            ->where('host', $host)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->exists();
    }

    protected function isEnvironmentManagedUser(string $username, string $host): bool
    {
        return $this->service->server->databaseUsers()->where('username', $username)->where('host', $host)
            ->whereNotNull('environment_attachment_id')->exists();
    }

    public function creationRules(array $input): array
    {
        return [
            'type' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $databaseExists = $this->service->server->database();
                    if ($databaseExists) {
                        $fail('You already have a database service on the server.');
                    }
                },
            ],
        ];
    }

    /**
     * @throws ServiceInstallationFailed
     * @throws SSHError
     */
    public function install(): void
    {
        $version = str_replace('.', '', $this->service->version);
        $command = $this->installScript();
        $this->service->server->ssh()
            ->setLog($this->service->log)
            ->exec($command, 'install-'.$this->service->name.'-'.$version);
        $status = $this->service->server->systemd()->status($this->unit());
        $this->service->validateInstall($status);
        $this->service->server->os()->cleanup();
        event('service.installed', $this->service);
        app(SyncDatabases::class)->sync($this->service->server);
    }

    protected function installScript(): View
    {
        $version = str_replace('.', '', $this->service->version);

        return view($this->getScriptView('install-'.$version));
    }

    public function deletionRules(): array
    {
        return [
            'service' => [
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (EnvironmentAttachment::forService($this->service)->exists()) {
                        $fail('Detach environment resources and finish cleanup before removing this service.');
                    }
                    $hasDatabase = $this->service->server->databases()->exists();
                    if ($hasDatabase) {
                        $fail('You have database(s) on the server.');
                    }
                    $hasDatabaseUser = $this->service->server->databaseUsers()->exists();
                    if ($hasDatabaseUser) {
                        $fail('You have database user(s) on the server.');
                    }
                },
                AptSources::holdRule($this->service->server),
            ],
        ];
    }

    /**
     * @throws SSHError
     */
    public function uninstall(): void
    {
        AptSources::assertCanUninstall($this->service->server);
        $version = $this->service->version;
        $command = view($this->getScriptView('uninstall'));
        $this->service->server->ssh()->exec($command, 'uninstall-'.$this->service->name.'-'.$version);
        event('service.uninstalled', $this->service);
        $this->service->server->os()->cleanup();
    }

    /**
     * @throws SSHError
     */
    public function create(string $name, string $charset, string $collation): void
    {
        $this->service->server->ssh()->exec(
            view($this->getScriptView('create'), [
                'name' => $name,
                'charset' => $charset,
                'collation' => $collation,
                'managed' => EnvironmentAttachment::query()->where('server_id', $this->service->server_id)
                    ->whereHasMorph('attachable', [\App\Models\Database::class], fn ($query) => $query->where('name', $name))->exists(),
            ]),
            'create-database'
        );
    }

    /**
     * @throws SSHError
     */
    public function delete(string $name): void
    {
        $this->service->server->ssh()->exec(
            view($this->getScriptView('delete'), [
                'name' => $name,
            ]),
            'delete-database'
        );
    }

    /**
     * @throws SSHError
     */
    public function createUser(string $username, string $password, string $host): void
    {
        $this->service->server->ssh()->exec(
            view($this->getScriptView('create-user'), [
                'username' => $username,
                'password' => $password,
                'host' => $host,
                'managed' => $this->isEnvironmentManagedUser($username, $host),
                'owner' => $this->service->server->databaseUsers()->where('username', $username)->where('host', $host)->first()?->environmentAttachment?->credentials['username'] === $username,
            ]),
            'create-user'
        );
    }

    /**
     * @throws SSHError
     */
    public function updateUser(string $username, string $host, ?string $newPassword = null, ?string $newHost = null): void
    {
        $this->service->server->ssh()->exec(
            view($this->getScriptView('update-user'), [
                'username' => $username,
                'host' => $host,
                'newPassword' => $newPassword,
                'newHost' => $newHost,
            ]),
            'update-user'
        );
    }

    /**
     * @throws SSHError
     */
    public function deleteUser(string $username, string $host): void
    {
        $this->service->server->ssh()->exec(
            view($this->getScriptView('delete-user'), [
                'username' => $username,
                'host' => $host,
                'managed' => $this->isEnvironmentManagedUser($username, $host),
            ]),
            'delete-user'
        );
    }

    /**
     * @throws SSHError
     */
    public function link(string $username, string $host, array $databases, string $permission = 'admin'): void
    {
        $ssh = $this->service->server->ssh();
        $version = $this->service->version;

        foreach ($databases as $database) {
            $ssh->exec(
                view($this->getScriptView('link'), [
                    'username' => $username,
                    'host' => $host,
                    'database' => $database,
                    'version' => $version,
                    'permission' => $permission,
                ]),
                'link-user-to-database'
            );
        }
    }

    /**
     * @throws SSHError
     */
    public function unlink(string $username, string $host): void
    {
        $version = $this->service->version;

        $this->service->server->ssh()->exec(
            view($this->getScriptView('unlink'), [
                'username' => $username,
                'host' => $host,
                'version' => $version,
            ]),
            'unlink-user-from-databases'
        );
    }

    /**
     * @throws SSHError
     */
    public function runBackup(BackupFile $backupFile): void
    {
        $backupFile->database_engine = $this->service->name;

        try {
            $backupFile->database_version = BackupFile::normalizeVersion($this->version());
        } catch (Throwable $e) {
            ServerLog::log($this->service->server, 'backup-database-version-capture-failed', $e->getMessage());
            $backupFile->database_version = null;
        }

        $this->service->server->ssh()->exec(
            view($this->getScriptView('backup'), [
                'path' => $backupFile->tempPath(),
                'database' => $backupFile->backup->database->name,
            ]),
            'backup-database'
        );

        $size = trim($this->service->server->ssh()->exec(
            'stat -c%s '.escapeshellarg($backupFile->tempPath()).' || true',
            'backup-size'
        ));

        $backupFile->backup->storage->provider()->ssh($this->service->server)->upload(
            $backupFile->tempPath(),
            $backupFile->path(),
        );

        $this->service->server->os()->deleteFile($backupFile->tempPath());

        $backupFile->size = is_numeric($size) ? (int) $size : null;
        $backupFile->save();
    }

    /**
     * @throws SSHError
     */
    public function restoreBackup(BackupFile $backupFile, string $database): void
    {
        $tempPath = $backupFile->tempPath($this->service->server);

        $backupFile->backup->storage->provider()->ssh($this->service->server)->download(
            $backupFile->path(),
            $tempPath,
        );

        $this->service->server->ssh()->exec(
            view($this->getScriptView('restore'), [
                'database' => $database,
                'path' => $tempPath,
            ]),
            'restore-database'
        );
    }

    /**
     * @throws SSHError
     */
    public function getCharsets(): array
    {
        $data = $this->service->server->ssh()->exec(
            view($this->getScriptView('get-charsets')),
            'get-database-charsets'
        );

        $charsets = $this->tableToArray($data);

        $results = [];

        foreach ($charsets as $charset) {
            $collation = $charset[0];
            $charsetName = $charset[1];

            if (empty($charsetName) || $charsetName === 'NULL') {
                continue;
            }

            if (! isset($results[$charsetName])) {
                $results[$charsetName] = [
                    'default' => null,
                    'list' => [],
                ];
            }

            $results[$charsetName]['list'][] = $collation;

            if (($charset[3] ?? null) === 'Yes') {
                $results[$charsetName]['default'] = $collation;
            }
        }

        ksort($results);

        return [
            'charsets' => $results,
            'defaultCharset' => $this->defaultCharset,
        ];
    }

    /**
     * @throws SSHError
     */
    public function getDatabases(): array
    {
        $data = $this->service->server->ssh()->exec(
            view($this->getScriptView('get-db-list')),
            'get-db-list'
        );

        $databases = $this->tableToArray($data);

        return array_values(array_filter($databases, fn ($database): bool => ! in_array($database[0], $this->systemDbs)));
    }

    /**
     * @throws SSHError
     */
    public function getUsers(): array
    {
        $data = $this->service->server->ssh()->exec(
            view($this->getScriptView('get-users-list')),
            'get-users-list'
        );

        $users = $this->tableToArray($data);

        $users = array_values(array_filter($users, fn ($users): bool => ! in_array($users[0], $this->systemUsers)));

        foreach ($users as $key => $user) {
            $databases = explode(',', $user[2]);
            $databases = array_values(array_filter($databases, fn ($database): bool => ! in_array($database, $this->systemDbs)));
            $users[$key][2] = implode(',', $databases);
        }

        return $users;
    }

    /**
     * @return array<array<string>>
     */
    protected function tableToArray(string $data, bool $keepHeader = false): array
    {
        $lines = explode("\n", trim($data));

        if (! $keepHeader) {
            for ($i = 0; $i < $this->headerLines; $i++) {
                array_shift($lines);
            }
        }

        if ($this->removeLastRow) {
            array_pop($lines);
        }

        $rows = [];
        foreach ($lines as $line) {
            $separator = $this->separator === '' || $this->separator === '0' ? "\t" : $this->separator;
            $row = explode($separator, $line);
            $row = array_map('trim', $row);
            $rows[] = $row;
        }

        return $rows;
    }
}
