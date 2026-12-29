<?php

namespace App\Services\Database;

use App\DTOs\ServiceLog;
use App\Exceptions\SSHError;
use App\Services\HasLogs;
use App\Services\SupportsNetworking;
use App\SSH\OS\AptSources;
use App\Support\Sql;
use Illuminate\Contracts\View\View;

class Mysql extends AbstractDatabase implements HasLogs, SupportsNetworking
{
    use ManagesMysqlNetworking;

    protected array $systemDbs = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    protected array $systemUsers = [
        'root',
        'mysql.session',
        'mysql.sys',
        'mysql.infoschema',
    ];

    protected string $defaultCharset = 'utf8mb4';

    public static function id(): string
    {
        return 'mysql';
    }

    public static function type(): string
    {
        return 'database';
    }

    public function unit(): string
    {
        return 'mysql';
    }

    protected function installScript(): View
    {
        return view($this->getScriptView('install'), [
            'version' => $this->service->version,
            'aptSource' => AptSources::view($this->service->server, 'mysql', $this->service->version),
        ]);
    }

    /**
     * With partial revokes on, the grant takes the plain name, which always fits.
     *
     * @throws SSHError
     */
    public function ungrantableDatabases(array $databases): array
    {
        $tooLong = Sql::tooLongToGrant($databases);

        if ($tooLong === []) {
            return [];
        }

        $output = $this->service->server->ssh()->exec("sudo mysql -N -e \"SHOW GLOBAL VARIABLES LIKE 'partial_revokes'\"");

        return preg_match('/^partial_revokes\s+ON$/m', trim($output)) === 1 ? [] : $tooLong;
    }

    public function versionCommand(): ?string
    {
        return 'mysql -V | grep -oE \'[0-9]+\.[0-9]+\.[0-9]+\' | head -n 1';
    }

    protected function networkingManagesXPlugin(): bool
    {
        return true;
    }

    public function resourceXPort(): int
    {
        $output = $this->service->server->ssh()->clearLog()->exec("sudo mysql -N -e \"SHOW VARIABLES LIKE 'mysqlx_port'\"");

        return preg_match('/^mysqlx_port\s+(\d+)$/m', trim($output), $matches) === 1 ? (int) $matches[1] : 33060;
    }

    public function logs(): array
    {
        return [
            new ServiceLog(
                key: 'mysql:journal',
                serviceLabel: 'MySQL',
                label: 'Service journal',
                source: ServiceLog::SOURCE_JOURNAL,
                target: 'mysql.service',
            ),
        ];
    }
}
