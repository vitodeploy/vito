<?php

namespace App\Services\Database;

use App\DTOs\ServiceLog;
use App\Enums\DatabaseUserStatus;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Services\HasLogs;
use App\Services\SupportsNetworking;
use App\SSH\OS\AptSources;
use Illuminate\Contracts\View\View;

class Postgresql extends AbstractDatabase implements HasLogs, SupportsNetworking
{
    use ManagesDatabaseNetworking;

    protected array $systemDbs = ['template0', 'template1', 'postgres'];

    /**
     * @var string[]
     */
    protected array $systemUsers = ['postgres'];

    protected string $defaultCharset = 'UTF8';

    protected string $defaultCollation = 'C.utf8';

    protected int $headerLines = 2;

    protected string $separator = '|';

    protected bool $removeLastRow = true;

    public function usesHost(): bool
    {
        return false;
    }

    public function databaseUserExists(Server $server, string $username, string $host, ?DatabaseUser $ignore = null): bool
    {
        return $server->databaseUsers()
            ->where('username', $username)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->exists();
    }

    public static function id(): string
    {
        return 'postgresql';
    }

    public static function type(): string
    {
        return 'database';
    }

    public function unit(): string
    {
        return 'postgresql';
    }

    protected function installScript(): View
    {
        return view($this->getScriptView('install'), [
            'version' => $this->service->version,
            'isDebian' => $this->service->server->os->isDebian(),
            'aptSource' => AptSources::view($this->service->server, 'postgresql'),
        ]);
    }

    public function versionCommand(): ?string
    {
        return 'psql --version | grep -oE \'[0-9]+\.[0-9]+(\.[0-9]+)?\' | head -n 1';
    }

    public function networkingPort(): int
    {
        return 5432;
    }

    /**
     * @throws SSHError
     */
    protected function writeNetworkingConfig(bool $enable): void
    {
        $this->service->server->ssh()->exec(
            view($this->getNetworkingScriptView('write-networking'), [
                ...$this->networkingScriptData(),
                'address' => $enable ? '*' : 'localhost',
                'open' => $enable,
            ]),
            ($enable ? 'enable' : 'disable').'-postgresql-networking'
        );
    }

    /**
     * @throws SSHError
     */
    protected function runNetworkingRollback(): void
    {
        $this->service->server->ssh()->exec(
            view($this->getNetworkingScriptView('rollback-networking'), $this->networkingScriptData()),
            'rollback-postgresql-networking'
        );
    }

    /**
     * @throws SSHError
     */
    protected function verifyNetworking(bool $expectedOpen): void
    {
        $expected = $expectedOpen ? '*' : 'localhost';

        if (! $this->networkingValueMatches($this->networkingListenAddresses(), $expected)) {
            throw new SSHCommandError("{$this->service->name} is not listening on {$expected} after the restart.");
        }
        $this->service->jsonUpdate('type_data', 'networking_dual_stack', $expectedOpen, save: false);
    }

    public function networkingProbeCommand(): string
    {
        return 'timeout 10 sudo -u postgres psql -tAc "SHOW listen_addresses"';
    }

    public function parseNetworkingProbe(string $output): ?bool
    {
        if (trim($output) === '') {
            return null;
        }

        return $this->networkingValueMatches($output, '0.0.0.0', '*', '::');
    }

    /**
     * @throws SSHError
     */
    private function networkingListenAddresses(): string
    {
        return $this->service->server->ssh()->clearLog()->exec($this->networkingProbeCommand());
    }

    /**
     * @return array<string, string>
     */
    private function networkingScriptData(): array
    {
        $directory = sprintf('/etc/postgresql/%s/main', $this->service->version);

        return [
            'conf' => $directory.'/postgresql.conf',
            'hba' => $directory.'/pg_hba.conf',
            'directory' => $directory.'/conf.d',
            'dropIn' => $directory.'/conf.d/zz-vito-networking.conf',
        ];
    }

    /**
     * @param  array<string>  $databases
     *
     * @throws SSHError
     */
    public function link(string $username, string $host, array $databases, string $permission = 'admin'): void
    {
        foreach ($databases as $database) {
            $this->reconcilePrivileges($database);
        }
    }

    /**
     * @throws SSHError
     */
    public function unlink(string $username, string $host): void
    {
        foreach ($this->userDatabases($username, $host) as $database) {
            $this->reconcilePrivileges($database, [$username]);
        }
    }

    /**
     * @throws SSHError
     */
    public function deleteUser(string $username, string $host): void
    {
        $attachment = $this->service->databaseUsers()->where('username', $username)->where('host', $host)->first()?->environmentAttachment;
        $linked = $this->userDatabases($username, $host);
        foreach (array_unique([...$linked, ...$this->dependentDatabases($username)]) as $database) {
            if ($attachment) {
                $this->service->server->ssh()->exec(view($this->getScriptView('reassign-user'), [
                    'username' => $username, 'database' => $database,
                    'owner' => ! $attachment->isDeleting() && $username !== $attachment->credentials['username'] ? $attachment->credentials['username'] : 'postgres',
                ]), 'reassign-database-user');
            } else {
                $this->service->server->ssh()->exec(view($this->getScriptView('drop-privileges'), [
                    'username' => $username, 'database' => $database,
                ]), 'drop-database-user-privileges');
            }
            if (in_array($database, $linked, true)) {
                $this->reconcilePrivileges($database, [$username]);
            }
        }

        parent::deleteUser($username, $host);
    }

    public function logs(): array
    {
        return [
            new ServiceLog(
                key: 'postgresql:journal',
                serviceLabel: 'PostgreSQL',
                label: 'Service journal',
                source: ServiceLog::SOURCE_JOURNAL,
                target: 'postgresql.service',
            ),
        ];
    }

    /**
     * @param  array<int, string>  $revokeOnly
     *
     * @throws SSHError
     */
    private function reconcilePrivileges(string $database, array $revokeOnly = []): void
    {
        $roster = $this->service->databaseUsers()
            ->with('environmentAttachment')
            ->get()
            ->filter(fn (DatabaseUser $user): bool => $user->environment_attachment_id === null || $user->status === DatabaseUserStatus::READY)
            ->filter(fn (DatabaseUser $user): bool => in_array($database, (array) $user->databases, true))
            ->filter(fn (DatabaseUser $user): bool => ! in_array($user->username, $revokeOnly, true))
            ->map(fn (DatabaseUser $user): array => [
                'username' => $user->username,
                'permission' => $user->permission->value,
                'owner' => $user->environmentAttachment && $user->username !== $user->environmentAttachment->credentials['username']
                    ? $user->environmentAttachment->credentials['username'] : null,
            ])
            ->values()
            ->all();

        if ($roster === [] && $revokeOnly === []) {
            return;
        }

        $usernames = array_column($roster, 'username');

        $grantCreators = array_values(array_unique(array_merge(
            ['postgres'],
            array_column(
                array_filter($roster, fn (array $user): bool => in_array($user['permission'], ['admin', 'write'], true)),
                'username'
            )
        )));

        $scrubUsers = array_values(array_unique(array_merge($usernames, $revokeOnly)));

        $revokeCreators = array_values(array_unique(array_merge(['postgres'], $usernames, $revokeOnly)));

        $this->service->server->ssh()->exec(
            view($this->getScriptView('reconcile'), [
                'database' => $database,
                'version' => $this->service->version,
                'users' => $roster,
                'grantCreators' => $grantCreators,
                'revokeCreators' => $revokeCreators,
                'scrubUsers' => $scrubUsers,
            ]),
            'sync-database-privileges'
        );
    }

    /**
     * The databases where the role owns something or holds a privilege, whether it is linked to them or not.
     *
     * @return array<int, string>
     *
     * @throws SSHError
     */
    private function dependentDatabases(string $username): array
    {
        $output = $this->service->server->ssh()->exec(
            view($this->getScriptView('get-user-databases'), ['username' => $username]),
            'get-database-user-databases'
        );
        preg_match('/^\[.*\]/m', $output, $json);

        return (array) json_decode($json[0] ?? '[]', true);
    }

    /**
     * @return array<int, string>
     */
    private function userDatabases(string $username, string $host): array
    {
        $user = $this->service->databaseUsers()
            ->where('username', $username)
            ->where('host', $host)
            ->first();

        return $user === null ? [] : (array) $user->databases;
    }
}
