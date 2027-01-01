<?php

namespace App\Providers;

use App\Enums\OperatingSystem;
use App\Plugins\RegisterServiceType;
use App\Services\Database\Clickhouse;
use App\Services\Database\Mariadb;
use App\Services\Database\Mysql;
use App\Services\Database\Postgresql;
use App\Services\Fail2ban\Fail2ban;
use App\Services\Firewall\Ufw;
use App\Services\LogAnalysis\GoAccess\GoAccess;
use App\Services\Monitoring\RemoteMonitor\RemoteMonitor;
use App\Services\Monitoring\VitoAgent\VitoAgent;
use App\Services\NodeJS\NodeJS;
use App\Services\PHP\PHP;
use App\Services\ProcessManager\Supervisor;
use App\Services\Redis\Redis;
use App\Services\Valkey\Valkey;
use App\Services\VPN\WireGuard;
use App\Services\Webserver\Apache;
use App\Services\Webserver\Caddy;
use App\Services\Webserver\Nginx;
use Illuminate\Support\ServiceProvider;

class ServiceTypeServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->webservers();
        $this->databases();
        $this->memoryDatabases();
        $this->firewalls();
        $this->fail2ban();
        $this->processManagers();
        $this->monitoring();
        $this->logAnalysis();
        $this->php();
        $this->node();
        $this->vpn();
    }

    private function webservers(): void
    {
        RegisterServiceType::make(Nginx::id())
            ->type(Nginx::type())
            ->label('Nginx')
            ->handler(Nginx::class)
            ->data(['creates_site_ssls' => true, 'default' => true])
            ->configPaths([
                [
                    'name' => 'nginx.conf',
                    'path' => '/etc/nginx/nginx.conf',
                    'sudo' => true,
                ],
            ])
            ->register();

        RegisterServiceType::make(Caddy::id())
            ->type(Caddy::type())
            ->label('Caddy (beta)')
            ->handler(Caddy::class)
            ->data(['creates_site_ssls' => false])
            ->configPaths([
                [
                    'name' => 'Caddyfile',
                    'path' => '/etc/caddy/Caddyfile',
                    'sudo' => true,
                ],
            ])
            ->register();

        RegisterServiceType::make(Apache::id())
            ->type(Apache::type())
            ->label('Apache (beta)')
            ->handler(Apache::class)
            ->data(['creates_site_ssls' => true])
            ->configPaths([
                [
                    'name' => 'apache2.conf',
                    'path' => '/etc/apache2/apache2.conf',
                    'sudo' => true,
                ],
            ])
            ->register();
    }

    private function databases(): void
    {
        RegisterServiceType::make(Mysql::id())
            ->type(Mysql::type())
            ->label('MySQL')
            ->handler(Mysql::class)
            ->versions([
                '9.7',
                '8.4',
            ])
            ->configPaths([
                [
                    'name' => 'my.cnf',
                    'path' => '/etc/mysql/my.cnf',
                    'sudo' => true,
                ],
                [
                    'name' => 'mysqld.cnf',
                    'path' => '/etc/mysql/mysql.conf.d/mysqld.cnf',
                    'sudo' => true,
                ],
            ])
            ->register();
        RegisterServiceType::make(Postgresql::id())
            ->type(Postgresql::type())
            ->label('PostgreSQL')
            ->handler(Postgresql::class)
            ->versions([
                '18',
                '17',
                '16',
                '15',
            ])
            ->configPaths([
                [
                    'name' => 'postgresql.conf',
                    'path' => '/etc/postgresql/{version}/main/postgresql.conf',
                    'sudo' => true,
                ],
                [
                    'name' => 'pg_hba.conf',
                    'path' => '/etc/postgresql/{version}/main/pg_hba.conf',
                    'sudo' => true,
                ],
                [
                    'name' => 'pg_ident.conf',
                    'path' => '/etc/postgresql/{version}/main/pg_ident.conf',
                    'sudo' => true,
                ],
            ])
            ->register();
        RegisterServiceType::make(Mariadb::id())
            ->type(Mariadb::type())
            ->label('MariaDB')
            ->handler(Mariadb::class)
            ->versions([
                '12.3',
                '11.8',
                '11.4',
                '10.11',
            ])
            ->unavailableVersions([
                OperatingSystem::UBUNTU26->value => ['11.4', '10.11'],
                OperatingSystem::DEBIAN13->value => ['11.4', '10.11'],
            ])
            ->configPaths([
                [
                    'name' => 'my.cnf',
                    'path' => '/etc/mysql/my.cnf',
                    'sudo' => true,
                ],
                [
                    'name' => '50-server.cnf',
                    'path' => '/etc/mysql/mariadb.conf.d/50-server.cnf',
                    'sudo' => true,
                ],
            ])
            ->register();
        RegisterServiceType::make(Clickhouse::id())
            ->type(Clickhouse::type())
            ->label('ClickHouse')
            ->handler(Clickhouse::class)
            ->versions([
                '26.8',
                '26.3',
            ])
            ->configPaths([
                [
                    'name' => 'config.xml',
                    'path' => '/etc/clickhouse-server/config.xml',
                    'sudo' => true,
                ],
                [
                    'name' => 'users.xml',
                    'path' => '/etc/clickhouse-server/users.xml',
                    'sudo' => true,
                ],
            ])
            ->register();
    }

    private function memoryDatabases(): void
    {
        RegisterServiceType::make(Redis::id())
            ->type(Redis::type())
            ->label('Redis')
            ->handler(Redis::class)
            ->configPaths([
                [
                    'name' => 'redis.conf',
                    'path' => '/etc/redis/redis.conf',
                    'sudo' => true,
                ],
            ])
            ->register();

        RegisterServiceType::make(Valkey::id())
            ->type(Valkey::type())
            ->label('Valkey')
            ->handler(Valkey::class)
            ->unavailableVersions([
                OperatingSystem::DEBIAN12->value => ['latest'],
            ])
            ->configPaths([
                [
                    'name' => 'valkey.conf',
                    'path' => '/etc/valkey/valkey.conf',
                    'sudo' => true,
                ],
            ])
            ->register();
    }

    private function firewalls(): void
    {
        RegisterServiceType::make(Ufw::id())
            ->type(Ufw::type())
            ->label('UFW')
            ->handler(Ufw::class)
            ->register();
    }

    private function fail2ban(): void
    {
        RegisterServiceType::make(Fail2ban::id())
            ->type(Fail2ban::type())
            ->label('Fail2ban')
            ->handler(Fail2ban::class)
            ->versions(['latest'])
            ->register();
    }

    private function processManagers(): void
    {
        RegisterServiceType::make(Supervisor::id())
            ->type(Supervisor::type())
            ->label('Supervisor')
            ->handler(Supervisor::class)
            ->configPaths([
                [
                    'name' => 'supervisord.conf',
                    'path' => '/etc/supervisor/supervisord.conf',
                    'sudo' => true,
                ],
            ])
            ->register();
    }

    private function monitoring(): void
    {
        RegisterServiceType::make(VitoAgent::id())
            ->type(VitoAgent::type())
            ->label('VitoAgent')
            ->handler(VitoAgent::class)
            ->register();

        RegisterServiceType::make(RemoteMonitor::id())
            ->type(RemoteMonitor::type())
            ->label('RemoteMonitor')
            ->handler(RemoteMonitor::class)
            ->register();
    }

    private function logAnalysis(): void
    {
        RegisterServiceType::make(GoAccess::id())
            ->type(GoAccess::type())
            ->label('GoAccess')
            ->handler(GoAccess::class)
            ->register();
    }

    private function php(): void
    {
        RegisterServiceType::make(PHP::id())
            ->type(PHP::type())
            ->label('PHP')
            ->handler(PHP::class)
            ->versions([
                '8.5',
                '8.4',
                '8.3',
                '8.2',
                '8.1',
                '8.0',
                '7.4',
                '7.3',
                '7.2',
                '7.1',
                '7.0',
                '5.6',
            ])
            ->data([
                'extensions' => [
                    'imagick',
                    'exif',
                    'gmagick',
                    'gmp',
                    'intl',
                    'sqlite3',
                    'opcache',
                ],
            ])
            ->configPaths([
                [
                    'name' => 'fpm/php.ini',
                    'path' => '/etc/php/{version}/fpm/php.ini',
                    'sudo' => true,
                ],
                [
                    'name' => 'cli/php.ini',
                    'path' => '/etc/php/{version}/cli/php.ini',
                    'sudo' => true,
                ],
            ])
            ->register();
    }

    private function node(): void
    {
        RegisterServiceType::make(NodeJS::id())
            ->type(NodeJS::type())
            ->label('Node.js (Deprecated)')
            ->handler(NodeJS::class)
            ->versions([
                '22',
                '20',
                '18',
                '16',
            ])
            ->register();
    }

    private function vpn(): void
    {
        RegisterServiceType::make(WireGuard::id())
            ->type(WireGuard::type())
            ->label('WireGuard')
            ->handler(WireGuard::class)
            ->register();
    }
}
