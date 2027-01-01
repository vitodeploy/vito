<?php

namespace App\SSH\OS;

use App\Enums\OperatingSystem;
use App\Exceptions\SSHCommandError;
use App\Models\Server;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type AptSource array{id: string, label: string, file: string, uri: string, suite: string, components: string, arch: bool, keyring: string, key_urls: list<string>, fingerprints: list<string>, match: list<string>, rekey?: list<AptSourceRekey>}
 * @phpstan-type AptSourceRekey array{file: string, hash: string, lines: string}
 * @phpstan-type AptSourceKey array{status: 'ok'|'expiring'|'expired'|'missing'|'invalid'|'unknown', days: ?int, expires_at: ?string}
 * @phpstan-type AptSourceDescription array{managed: ?string, key: AptSourceKey, refreshable: bool, outdated: list<string>}
 */
class AptSources
{
    public const RESTORE_HELD = 'A source update failed and the apt files were not restored. Restore them from the backup and dismiss the failed update on the Repositories page first.';

    public const SOURCES = [
        'php-sury' => [
            'service' => 'php',
            'legacy' => false,
            'label' => 'PHP',
            'file' => '/etc/apt/sources.list.d/php.list',
            'uri' => 'https://packages.sury.org/php/',
            'suite' => '{codename}',
            'components' => 'main',
            'arch' => false,
            'keyring' => '/usr/share/keyrings/sury-php-archive-keyring.gpg',
            'key_urls' => ['https://packages.sury.org/php/apt.gpg'],
            'fingerprints' => ['15058500A0235D97F5D10063B188E2B695BD4743'],
            'match' => ['packages.sury.org/php'],
            'unsupported_codenames' => ['focal'],
        ],
        'php-ondrej' => [
            'service' => 'php',
            'legacy' => true,
            'label' => 'PHP',
            'file' => null,
            'uri' => 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu',
            'suite' => '{codename}',
            'components' => 'main',
            'arch' => false,
            'keyring' => null,
            'key_urls' => [],
            'fingerprints' => [],
            'match' => ['ppa.launchpadcontent.net/ondrej/php', 'ppa.launchpad.net/ondrej/php'],
        ],
        'mysql' => [
            'service' => 'mysql',
            'legacy' => false,
            'label' => 'MySQL',
            'file' => '/etc/apt/sources.list.d/mysql.list',
            'uri' => 'http://repo.mysql.com/apt/{distro}',
            'suite' => '{codename}',
            'components' => 'mysql-{version}-lts',
            'arch' => false,
            'keyring' => '/usr/share/keyrings/mysql-archive-keyring.gpg',
            'key_urls' => ['https://repo.mysql.com/RPM-GPG-KEY-mysql-2025', 'https://repo.mysql.com/RPM-GPG-KEY-mysql-2023'],
            'fingerprints' => ['BCA43417C3B485DD128EC6D4B7B3B788A8D3785C'],
            'match' => ['repo.mysql.com/apt'],
        ],
        'mariadb' => [
            'service' => 'mariadb',
            'legacy' => false,
            'label' => 'MariaDB',
            'file' => '/etc/apt/sources.list.d/mariadb.list',
            'uri' => 'https://dlm.mariadb.com/repo/mariadb-server/{version}/repo/{distro}',
            'suite' => '{codename}',
            'components' => 'main',
            'arch' => false,
            'keyring' => '/etc/apt/keyrings/mariadb-keyring.gpg',
            'key_urls' => ['https://supplychain.mariadb.com/mariadb-keyring-2025.gpg', 'https://supplychain.mariadb.com/mariadb-keyring-2019.gpg'],
            'fingerprints' => ['177F4010FE56CA3336300305F1656F24C74CD1D8'],
            'match' => ['dlm.mariadb.com/repo/mariadb-server'],
        ],
        'postgresql' => [
            'service' => 'postgresql',
            'legacy' => false,
            'label' => 'PostgreSQL',
            'file' => '/etc/apt/sources.list.d/pgdg.list',
            'uri' => 'https://apt.postgresql.org/pub/repos/apt',
            'suite' => '{codename}-pgdg',
            'components' => 'main',
            'arch' => false,
            'keyring' => '/usr/share/keyrings/postgresql-archive-keyring.gpg',
            'key_urls' => ['https://www.postgresql.org/media/keys/ACCC4CF8.asc'],
            'fingerprints' => ['B97B0AFCAA1A47F044F244A07FCC7D46ACCC4CF8'],
            'match' => ['apt.postgresql.org/pub/repos/apt'],
        ],
        'clickhouse' => [
            'service' => 'clickhouse',
            'legacy' => false,
            'label' => 'ClickHouse',
            'file' => '/etc/apt/sources.list.d/clickhouse.list',
            'uri' => 'https://packages.clickhouse.com/deb',
            'suite' => 'lts',
            'components' => 'main',
            'arch' => true,
            'keyring' => '/usr/share/keyrings/clickhouse-keyring.gpg',
            'key_urls' => ['https://packages.clickhouse.com/rpm/lts/repodata/repomd.xml.key'],
            'fingerprints' => ['3A9EA1193A97B548BE1457D48919F6BD2B48D754'],
            'match' => ['packages.clickhouse.com/deb'],
        ],
        'nodejs' => [
            'service' => 'nodejs',
            'legacy' => false,
            'label' => 'Node.js',
            'file' => '/etc/apt/sources.list.d/nodesource.list',
            'uri' => 'https://deb.nodesource.com/node_{version}.x',
            'suite' => 'nodistro',
            'components' => 'main',
            'arch' => false,
            'keyring' => '/usr/share/keyrings/nodesource.gpg',
            'key_urls' => ['https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key'],
            'fingerprints' => ['6F71F525282841EEDAF851B42F59B5F99B1BE0B4'],
            'match' => ['deb.nodesource.com'],
        ],
        'caddy' => [
            'service' => 'caddy',
            'legacy' => false,
            'label' => 'Caddy',
            'file' => '/etc/apt/sources.list.d/caddy-stable.list',
            'uri' => 'https://dl.cloudsmith.io/public/caddy/stable/deb/debian',
            'suite' => 'any-version',
            'components' => 'main',
            'arch' => false,
            'keyring' => '/usr/share/keyrings/caddy-stable-archive-keyring.gpg',
            'key_urls' => ['https://dl.cloudsmith.io/public/caddy/stable/gpg.key'],
            'fingerprints' => ['65760C51EDEA2017CEA2CA15155B6D79CA56EA34'],
            'match' => ['dl.cloudsmith.io/public/caddy/stable'],
        ],
        'goaccess' => [
            'service' => 'goaccess',
            'legacy' => false,
            'label' => 'GoAccess',
            'file' => '/etc/apt/sources.list.d/goaccess.list',
            'uri' => 'https://deb.goaccess.io/',
            'suite' => '{codename}',
            'components' => 'main',
            'arch' => true,
            'keyring' => '/usr/share/keyrings/goaccess.gpg',
            'key_urls' => ['https://deb.goaccess.io/gnugpg.key'],
            'fingerprints' => ['C03B48887D5E56B046715D3297BD1A0133449C3D'],
            'match' => ['deb.goaccess.io'],
        ],
        'mise' => [
            'service' => 'mise',
            'legacy' => false,
            'label' => 'mise',
            'file' => '/etc/apt/sources.list.d/mise.list',
            'uri' => 'https://mise.jdx.dev/deb',
            'suite' => 'stable',
            'components' => 'main',
            'arch' => true,
            'keyring' => '/etc/apt/keyrings/mise-archive-keyring.gpg',
            'key_urls' => ['https://mise.jdx.dev/gpg-key.pub'],
            'fingerprints' => ['24853EC9F655CE80B48E6C3A8B81C9D17413A06D'],
            'match' => ['mise.jdx.dev/deb'],
        ],
    ];

    public const CODENAME = '/\A[a-z]{2,20}\z/';

    private const VERSION = '/\A[0-9]{1,2}(\.[0-9]{1,2})?\z/';

    private const LIVE_CODENAME = 'vitolivecodename';

    private const EXPIRING_DAYS = 30;

    public static function target(string $service): string
    {
        return $service === 'php' ? 'php-sury' : $service;
    }

    /**
     * @return AptSource
     *
     * @throws SSHCommandError
     */
    public static function render(string $id, OperatingSystem $os, ?string $version = null, ?string $codename = null): array
    {
        $entry = self::SOURCES[$id] ?? null;

        if ($entry === null || $entry['legacy']) {
            throw new SSHCommandError('Vito does not install this repository.');
        }

        $templates = [$entry['uri'], $entry['suite'], $entry['components']];
        if (str_contains(implode(' ', $templates), '{version}') && ($version === null || preg_match(self::VERSION, $version) !== 1)) {
            throw new SSHCommandError('Invalid repository version.');
        }

        [$uri, $suite, $components] = array_map(fn (string $template): string => str_replace('{version}', (string) $version, self::fill($template, $os, $codename)), $templates);

        return [
            'id' => $id,
            'label' => $entry['label'],
            'file' => $entry['file'],
            'uri' => $uri,
            'suite' => $suite,
            'components' => $components,
            'arch' => $entry['arch'],
            'keyring' => $entry['keyring'],
            'key_urls' => $entry['key_urls'],
            'fingerprints' => $entry['fingerprints'],
            'match' => $entry['match'],
        ];
    }

    /**
     * @param  array<string, mixed>  $repository
     * @return AptSource
     *
     * @throws SSHCommandError
     */
    public static function current(string $id, array $repository): array
    {
        $entry = self::SOURCES[$id] ?? null;

        if ($entry === null || $entry['legacy']) {
            throw new SSHCommandError('Vito does not install this repository.');
        }

        return [
            'id' => $id,
            'label' => $entry['label'],
            'file' => $repository['file'],
            'uri' => $repository['uris'][0],
            'suite' => $repository['suites'][0] ?? '',
            'components' => implode(' ', $repository['components']),
            'arch' => $entry['arch'],
            'keyring' => $entry['keyring'],
            'key_urls' => $entry['key_urls'],
            'fingerprints' => $entry['fingerprints'],
            'match' => $entry['match'],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SSHCommandError
     */
    public static function view(Server $server, string $id, ?string $version = null): array
    {
        self::assertNotHeld($server);

        $view = self::escape(self::render($id, $server->os, $version, self::LIVE_CODENAME));

        return [
            ...$view,
            'suite' => (string) preg_replace("/\\A''|''\\z/", '', str_replace(self::LIVE_CODENAME, "'\"\$VITO_CODENAME\"'", $view['suite'])),
        ];
    }

    public static function restoreHeld(Server $server): bool
    {
        return ($server->feature_data['apt_repositories']['migration']['outcome'] ?? null) === 'restore_failed';
    }

    public static function holdRule(Server $server): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($server): void {
            if (self::restoreHeld($server)) {
                $fail(self::RESTORE_HELD);
            }
        };
    }

    /**
     * @throws ValidationException
     */
    public static function assertCanUninstall(Server $server): void
    {
        if (self::restoreHeld($server)) {
            throw ValidationException::withMessages(['service' => self::RESTORE_HELD]);
        }
    }

    /**
     * @throws SSHCommandError
     */
    public static function assertNotHeld(Server $server): void
    {
        if (self::restoreHeld($server)) {
            throw new SSHCommandError(self::RESTORE_HELD);
        }
    }

    /**
     * @param  AptSource  $source
     * @return array{label: string, file: string, uri: string, suite: string, components: string, arch: bool, keyring: string, keyUrls: list<string>, fingerprints: string, keyError: string, match: string, serviceMatch: string, versionMatch: string, unsupportedCodenames: list<string>}
     */
    public static function escape(array $source): array
    {
        $entry = self::SOURCES[$source['id']];
        $serviceMatch = collect(self::SOURCES)
            ->filter(fn (array $other): bool => $other['service'] === $entry['service'])
            ->flatMap(fn (array $other): array => $other['match'])
            ->implode(' ');
        $versionMatch = match (true) {
            str_contains($entry['uri'], '{version}') => (string) preg_replace('#\A[a-z]+://#i', '', $source['uri']),
            str_contains($entry['components'], '{version}') => $source['components'],
            default => '',
        };

        return [
            'label' => $source['label'],
            'file' => escapeshellarg($source['file']),
            'uri' => escapeshellarg($source['uri']),
            'suite' => escapeshellarg($source['suite']),
            'components' => escapeshellarg($source['components']),
            'arch' => $source['arch'],
            'keyring' => escapeshellarg($source['keyring']),
            'keyUrls' => array_map(escapeshellarg(...), $source['key_urls']),
            'fingerprints' => escapeshellarg(implode(' ', array_filter($source['fingerprints'], fn (string $fingerprint): bool => preg_match('/\A[A-F0-9]{40}\z/', $fingerprint) === 1))),
            'keyError' => escapeshellarg("VITO_APT_MSG|No valid signing key matching the fingerprints Vito trusts was found for {$source['label']}. Vito needs an update for this source."),
            'match' => escapeshellarg($source['match'][0]),
            'serviceMatch' => escapeshellarg($serviceMatch),
            'versionMatch' => escapeshellarg($versionMatch),
            'unsupportedCodenames' => array_map(escapeshellarg(...), $entry['unsupported_codenames'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $repository
     */
    public static function identify(array $repository): ?string
    {
        foreach ($repository['uris'] ?? [] as $uri) {
            $location = strtolower(rtrim((string) preg_replace('/\A[a-z0-9+.-]+:\/\//i', '', (string) $uri), '/'));
            foreach (self::SOURCES as $id => $entry) {
                foreach ($entry['match'] as $prefix) {
                    if ($location === $prefix || str_starts_with($location, $prefix.'/')) {
                        return $id;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $repository
     */
    public static function version(string $id, array $repository, OperatingSystem $os): ?string
    {
        $entry = self::SOURCES[$id];

        foreach (['uri' => $repository['uris'] ?? [], 'components' => $repository['components'] ?? []] as $field => $values) {
            if (! str_contains($entry[$field], '{version}')) {
                continue;
            }

            $template = $field === 'uri' ? rtrim((string) parse_url($entry['uri'], PHP_URL_PATH), '/') : $entry['components'];
            $pattern = '/'.($field === 'uri' ? '' : '\A').str_replace(preg_quote('{version}', '/'), '(?<version>[0-9.]+)', preg_quote(self::fill($template, $os), '/')).($field === 'uri' ? '(?:\/|\z)/' : '\z/');

            foreach ($values as $value) {
                $value = $field === 'uri' ? rtrim((string) parse_url((string) $value, PHP_URL_PATH), '/') : (string) $value;
                if (preg_match($pattern, $value, $match) === 1 && preg_match(self::VERSION, $match['version']) === 1) {
                    return $match['version'];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    public static function problemCount(array $stored, OperatingSystem $os): int
    {
        $checked = ! empty($stored['checked_at']) && (bool) ($stored['health_checked'] ?? false);

        $restoreFailed = (int) (($stored['migration']['outcome'] ?? null) === 'restore_failed');

        return $restoreFailed + (int) collect($stored['repositories'] ?? [])->sum(function (array $repository) use ($stored, $os, $checked): int {
            $description = self::describe($repository, $stored['keys'] ?? [], $os, $stored['codename'] ?? null);
            $enabled = (bool) ($repository['enabled'] ?? false);
            $keyError = $repository['key_error'] ?? null;

            return (int) ($enabled && $checked && ($repository['errors'] ?? []) !== [] && ! in_array($keyError, ['expired', 'missing'], true))
                + (int) ($enabled && in_array($description['key']['status'], ['expired', 'missing', 'expiring'], true))
                + (int) ($description['outdated'] !== []);
        });
    }

    /**
     * @param  array<string, mixed>  $repository
     * @param  array<string, array{status: string, fingerprints: list<string>, expires_at: ?string}>  $keys
     * @return AptSourceDescription
     */
    public static function describe(array $repository, array $keys, OperatingSystem $os, ?string $codename = null): array
    {
        $file = (string) ($repository['file'] ?? '');
        $managed = str_starts_with(basename($file), 'vito-') ? null : self::identify($repository);
        $entry = $managed !== null ? self::SOURCES[$managed] : null;
        $signedBy = $repository['signed_by'] ?? null;
        $keyring = is_string($signedBy) && str_starts_with($signedBy, '/') ? ($keys[$signedBy] ?? null) : null;
        $key = self::key($repository['key_error'] ?? null, $keyring);

        return [
            'managed' => $managed,
            'key' => $key,
            'refreshable' => $entry !== null && ! $entry['legacy'] && $signedBy === $entry['keyring'],
            'outdated' => $managed !== null ? self::outdated($managed, $repository, $key, $os, $codename) : [],
        ];
    }

    /**
     * @param  array{status: string, fingerprints: list<string>, expires_at: ?string}|null  $keyring
     * @return AptSourceKey
     */
    private static function key(?string $error, ?array $keyring): array
    {
        if (in_array($error, ['expired', 'missing', 'invalid'], true)) {
            return ['status' => $error, 'days' => null, 'expires_at' => $keyring['expires_at'] ?? null];
        }

        if ($keyring === null || $keyring['status'] === 'unreadable') {
            return ['status' => 'unknown', 'days' => null, 'expires_at' => null];
        }

        if ($keyring['status'] === 'missing') {
            return ['status' => 'missing', 'days' => null, 'expires_at' => null];
        }

        if ($keyring['expires_at'] === null) {
            return ['status' => 'ok', 'days' => null, 'expires_at' => null];
        }

        $seconds = now()->diffInSeconds($keyring['expires_at'], false);
        $days = (int) floor($seconds / 86400);

        return [
            'status' => $seconds <= 0 ? 'expired' : ($seconds <= self::EXPIRING_DAYS * 86400 ? 'expiring' : 'ok'),
            'days' => max($days, 0),
            'expires_at' => $keyring['expires_at'],
        ];
    }

    /**
     * @param  array<string, mixed>  $repository
     * @param  AptSourceKey  $key
     * @return list<string>
     */
    private static function outdated(string $id, array $repository, array $key, OperatingSystem $os, ?string $codename): array
    {
        if (! ($repository['enabled'] ?? false) || ! in_array('deb', $repository['types'] ?? [], true)) {
            return [];
        }

        $entry = self::SOURCES[$id];
        $target = self::target($entry['service']);

        if ($target !== $id) {
            $host = (string) parse_url(self::SOURCES[$target]['uri'], PHP_URL_HOST);

            return ["Vito now installs {$entry['label']} from {$host}."];
        }

        if ($entry['legacy']) {
            return [];
        }

        $reasons = self::drift($id, $repository, $os, $codename);

        $keyProblem = ($repository['key_error'] ?? null) !== null || in_array($key['status'], ['expired', 'missing'], true);
        if (($repository['signed_by'] ?? null) !== $entry['keyring'] && $keyProblem) {
            $reasons[] = "The signing key is {$key['status']} and is not in the keyring Vito manages.";
        }

        return $reasons;
    }

    /**
     * @param  array<string, mixed>  $repository
     * @return list<string>
     */
    public static function drift(string $id, array $repository, OperatingSystem $os, ?string $codename): array
    {
        $entry = self::SOURCES[$id];
        $reasons = [];
        $uris = array_map(fn (mixed $uri): string => AptRepositories::normalizeUri((string) $uri), $repository['uris'] ?? []);
        $uriPattern = self::pattern($entry['uri'], $os, true);
        if (collect($uris)->doesntContain(fn (string $uri): bool => preg_match($uriPattern, $uri) === 1)) {
            $reasons[] = "The repository address {$uris[0]} is not the one Vito uses (".str_replace('{version}', '…', AptRepositories::normalizeUri(self::fill($entry['uri'], $os))).').';
        }

        $suite = self::fill($entry['suite'], $os, $codename);
        $suites = $repository['suites'] ?? [];
        if (! in_array($suite, $suites, true)) {
            $reasons[] = 'Suite '.implode(' ', $suites)." does not match this server ({$suite}).";
        }

        return $reasons;
    }

    private static function fill(string $template, OperatingSystem $os, ?string $codename = null): string
    {
        $codename = $codename !== null && preg_match(self::CODENAME, $codename) === 1 ? $codename : $os->getCodename();

        return str_replace(['{codename}', '{distro}'], [$codename, $os->isDebian() ? 'debian' : 'ubuntu'], $template);
    }

    private static function pattern(string $template, OperatingSystem $os, bool $uri): string
    {
        $value = self::fill($template, $os);
        $value = $uri ? AptRepositories::normalizeUri($value) : $value;

        return '/\A'.str_replace(preg_quote('{version}', '/'), '(?<version>[0-9.]+)', preg_quote($value, '/')).'\z/';
    }
}
