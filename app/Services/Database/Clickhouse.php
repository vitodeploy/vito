<?php

namespace App\Services\Database;

use App\DTOs\ServiceLog;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Services\HasLogs;
use App\Services\SupportsNetworking;
use App\SSH\OS\AptSources;
use Closure;
use Illuminate\Contracts\View\View;

class Clickhouse extends AbstractDatabase implements HasLogs, SupportsNetworking
{
    use ManagesDatabaseNetworking;

    protected array $systemDbs = ['default', 'system', 'information_schema', 'INFORMATION_SCHEMA'];

    protected array $systemUsers = ['default'];

    protected string $defaultCharset = '';

    public static function id(): string
    {
        return 'clickhouse';
    }

    public static function type(): string
    {
        return 'database';
    }

    public function unit(): string
    {
        return 'clickhouse-server';
    }

    public function usesHost(): bool
    {
        return false;
    }

    public function usesCharsets(): bool
    {
        return false;
    }

    public function hasUnlistedGrants(): bool
    {
        return true;
    }

    public function reservedNames(): array
    {
        return array_values(array_unique([...$this->systemDbs, ...$this->systemUsers]));
    }

    public function databaseUserExists(Server $server, string $username, string $host, ?DatabaseUser $ignore = null): bool
    {
        return $server->databaseUsers()
            ->where('username', $username)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->exists();
    }

    public function creationRules(array $input): array
    {
        $rules = parent::creationRules($input);
        $rules['type'][] = function (string $attribute, mixed $value, Closure $fail): void {
            $server = $this->service->server;

            if ($server->getSshUser() === 'clickhouse'
                || $server->sites()->where('user', 'clickhouse')->exists()
                || $server->components()->where('user', 'clickhouse')->exists()) {
                $fail('The Linux user "clickhouse" is used by a site, an application or the login of this server. It must be removed or renamed before ClickHouse can be installed.');
            }
        };

        return $rules;
    }

    protected function installScript(): View
    {
        return view($this->getScriptView('install'), [
            'version' => $this->service->version,
            'aptSource' => AptSources::view($this->service->server, 'clickhouse'),
        ]);
    }

    public function versionCommand(): ?string
    {
        return 'clickhouse-client --version | grep -oE \'[0-9]+(\.[0-9]+)+\' | head -n 1';
    }

    public function getCharsets(): array
    {
        return ['charsets' => [], 'defaultCharset' => ''];
    }

    /**
     * @throws SSHError
     */
    public function getDatabases(): array
    {
        return array_map(
            fn (array $row): array => [$row[0], null, null],
            $this->rows('get-db-list', $this->systemDbs),
        );
    }

    /**
     * @throws SSHError
     */
    public function getUsers(): array
    {
        return array_map(
            fn (array $row): array => [$row[0], '', array_values(array_diff($row[2], $this->systemDbs)), $row[3] ?? 'admin'],
            $this->rows('get-users-list', $this->systemUsers),
        );
    }

    public function networkingPort(): int
    {
        return 9000;
    }

    /**
     * @throws SSHError
     */
    protected function writeNetworkingConfig(bool $enable): void
    {
        $this->service->server->ssh()->exec(
            view($this->getNetworkingScriptView('write-networking'), [
                ...$this->networkingScriptData(),
                'open' => $enable,
            ]),
            ($enable ? 'enable' : 'disable').'-clickhouse-networking'
        );
    }

    /**
     * @throws SSHError
     */
    protected function runNetworkingRollback(): void
    {
        $this->service->server->ssh()->exec(
            view($this->getNetworkingScriptView('rollback-networking'), $this->networkingScriptData()),
            'rollback-clickhouse-networking'
        );
    }

    /**
     * @throws SSHError
     */
    protected function verifyNetworking(bool $expectedOpen): void
    {
        $output = $this->service->server->ssh()->clearLog()->exec($this->networkingProbeCommand());

        if ($this->parseNetworkingProbe($output) !== $expectedOpen) {
            throw new SSHCommandError("{$this->service->name} is not listening on the expected address after the restart.");
        }
    }

    public function networkingProbeCommand(): string
    {
        return sprintf('timeout 10 ss -Hltn "sport = :%d"', $this->networkingPort());
    }

    public function parseNetworkingProbe(string $output): ?bool
    {
        if (! preg_match_all('/^\s*LISTEN\s+\d+\s+\d+\s+(\S+):'.$this->networkingPort().'\s/m', $output, $matches)) {
            return null;
        }

        return preg_grep('/^(127\.|\[::1\])/', $matches[1], PREG_GREP_INVERT) !== [];
    }

    public function logs(): array
    {
        return [
            new ServiceLog(
                key: 'clickhouse:error',
                serviceLabel: 'ClickHouse',
                label: 'Error log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/clickhouse-server/clickhouse-server.err.log',
            ),
            new ServiceLog(
                key: 'clickhouse:server',
                serviceLabel: 'ClickHouse',
                label: 'Server log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/clickhouse-server/clickhouse-server.log',
            ),
            new ServiceLog(
                key: 'clickhouse:journal',
                serviceLabel: 'ClickHouse',
                label: 'Service journal',
                source: ServiceLog::SOURCE_JOURNAL,
                target: 'clickhouse-server.service',
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function networkingScriptData(): array
    {
        return ['dropIn' => '/etc/clickhouse-server/config.d/zz-vito-networking.xml'];
    }

    /**
     * @param  array<string>  $systemNames
     * @return array<int, array<int, mixed>>
     *
     * @throws SSHError
     */
    private function rows(string $script, array $systemNames): array
    {
        $output = $this->service->server->ssh()->exec(view($this->getScriptView($script)), $script);
        $lines = array_filter(explode("\n", $output), fn (string $line): bool => str_starts_with($line, '['));
        $rows = array_filter(array_map(fn (string $line): mixed => json_decode($line, true), $lines), is_array(...));

        return array_values(array_filter($rows, fn (array $row): bool => ! in_array($row[0], $systemNames, true)));
    }
}
