<?php

namespace App\Services\Database;

use App\Actions\Backup\ManageBackupFile;
use App\Actions\Database\SyncDatabases;
use App\Enums\BackupType;
use App\Enums\ServiceStatus;
use App\Exceptions\ServiceInstallationFailed;
use App\Exceptions\SSHError;
use App\Models\Backup;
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

    protected string $defaultCollation = '';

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

    public function usesCharsets(): bool
    {
        return true;
    }

    public function hasUnlistedGrants(): bool
    {
        return false;
    }

    public function reservedNames(): array
    {
        return [];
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
        return $this->service->databaseUsers()->where('username', $username)->where('host', $host)
            ->whereNotNull('environment_attachment_id')->exists();
    }

    public function creationRules(array $input): array
    {
        return [
            'type' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $error = static::clashError(
                        $this->service->name,
                        $this->service->server->databaseServices()->pluck('name')->all()
                    );
                    if ($error) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    /**
     * @param  array<int, string>  $installedNames
     */
    public static function clashError(string $name, array $installedNames): ?string
    {
        if (in_array($name, $installedNames, true)) {
            return config("service.services.$name.label", $name).' is already installed on this server.';
        }

        $mysqlFamily = [Mysql::id(), Mariadb::id()];
        if (in_array($name, $mysqlFamily, true) && array_intersect($mysqlFamily, $installedNames) !== []) {
            return 'MySQL and MariaDB cannot be installed side by side: their apt packages conflict.';
        }

        return null;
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
        app(SyncDatabases::class)->sync($this->service->server, $this->service);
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
                    if ($this->service->databases()->exists()) {
                        $fail('You have database(s) on this service.');
                    }
                    if ($this->service->databaseUsers()->exists()) {
                        $fail('You have database user(s) on this service.');
                    }
                    $hasBackup = Backup::query()
                        ->where('type', BackupType::DATABASE)
                        ->whereHas('database', fn ($query) => $query->where('service_id', $this->service->id))
                        ->exists();
                    if ($hasBackup) {
                        $fail('You have database backup(s) of this service.');
                    }
                    if (! empty($this->service->type_data['needs_sync'] ?? null)) {
                        $fail($this->service->status === ServiceStatus::READY
                            ? 'Sync databases and database users before removing this service.'
                            : 'Start this service, then sync databases and database users before removing it.');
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
                    ->whereHasMorph('attachable', [\App\Models\Database::class], fn ($query) => $query->where('name', $name)->where('service_id', $this->service->id))->exists(),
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
                'owner' => $this->service->databaseUsers()->where('username', $username)->where('host', $host)->first()?->environmentAttachment?->credentials['username'] === $username,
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

    public function ungrantableDatabases(array $databases): array
    {
        return [];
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

        app(ManageBackupFile::class)->store($backupFile, $size);
    }

    /**
     * @throws SSHError
     */
    public function restoreBackup(BackupFile $backupFile, string $database): void
    {
        $tempPath = $backupFile->restoreTempPath($this->service->server);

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

    public function defaultCharset(): string
    {
        $charsets = $this->service->type_data['charsets'] ?? [];
        if (isset($charsets[$this->defaultCharset])) {
            return $this->defaultCharset;
        }

        return (string) ($this->service->type_data['defaultCharset'] ?? '') ?: (string) (array_key_first($charsets) ?? '');
    }

    public function defaultCollation(string $charset): string
    {
        $collations = $this->service->type_data['charsets'][$charset] ?? [];
        $list = $collations['list'] ?? [];
        if (! empty($collations['default'])) {
            return $collations['default'];
        }

        return in_array($this->defaultCollation, $list, true) ? $this->defaultCollation : (string) ($list[0] ?? '');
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

        $users = $this->tableToArray($data, columns: 3);

        $users = array_values(array_filter($users, fn ($users): bool => ! in_array($users[0], $this->systemUsers)));

        foreach ($users as $key => $user) {
            $databases = explode($this->separator ?: "\t", $user[2]);
            if ($this->usesHost()) {
                $databases = preg_replace('/\\\\([\\\\_%])/', '$1', $databases);
            }
            $databases = array_values(array_filter(array_unique($databases), fn ($database): bool => ! in_array($database, $this->systemDbs)));
            $users[$key] = [$user[0], $user[1], $databases];
        }

        return $users;
    }

    /**
     * @return array<array<string>>
     */
    protected function tableToArray(string $data, bool $keepHeader = false, int $columns = PHP_INT_MAX): array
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
            $row = explode($this->separator ?: "\t", $line, $columns);
            $row = array_map('trim', $row);
            $rows[] = $row;
        }

        return $rows;
    }
}
