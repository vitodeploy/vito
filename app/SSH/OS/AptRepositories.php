<?php

namespace App\SSH\OS;

use App\Enums\SecurityControlStatus;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\Server;
use Illuminate\Support\Carbon;

/**
 * @phpstan-import-type AptSource from AptSources
 * @phpstan-import-type AptSourceRekey from AptSources
 *
 * @phpstan-type AptRepository array{file: string, format: 'list'|'sources', line: int, end_line: int, field_line: int, enabled_line: ?int, types: list<string>, uris: list<string>, uri_count?: int, suites: list<string>, components: list<string>, architectures: list<string>, signed_by: ?string, enabled: bool, owner: array{kind: 'system'|'service'|'custom'|'other', label: ?string, distro: bool}, errors: list<string>, key_error: 'expired'|'missing'|'invalid'|null}
 * @phpstan-type AptKeyring array{status: 'ok'|'missing'|'unreadable', fingerprints: list<string>, expires_at: ?string}
 * @phpstan-type AptRepositoriesResult array{files: array<string, string>, repositories: list<AptRepository>, general_errors: list<string>, keys: array<string, AptKeyring>, codename: ?string, stale: bool, incomplete: bool, unreadable: bool, package_counts: ?AptPackageCounts, truncated: list<string>}
 * @phpstan-type AptPackageCounts array{lists: list<string>, counts: list<array{count: int, keys: list<string>}>}
 * @phpstan-type AptMigrationPackage array{name: string, installed: string, available: ?string, status: 'same'|'newer'|'older'|'missing'}
 * @phpstan-type AptMigrationResult array{stale: bool, packages: list<AptMigrationPackage>, simulation: array{ok: bool, errors: list<string>}, target_errors: list<string>, nolist: bool, result: 'ready'|'blocked', warnings: list<string>}
 */
class AptRepositories
{
    public const FILE_PATH = '/\A\/etc\/apt\/sources\.list(\.d\/[A-Za-z0-9_.-]+\.(list|sources))?\z/';

    public const HASH = '/\A[a-f0-9]{64}\z/';

    public const NAME = '/\A[a-z0-9][a-z0-9-]{0,39}\z/';

    public const PPA = '/\Appa:[a-z0-9][a-z0-9.+-]{0,63}\/[a-z0-9][a-z0-9.+-]{0,63}\z/';

    public const STALE = 'VITO_STALE';

    public const REDACT = 's#://[^/[:space:]]*@#://#g; s#(://[^?[:space:]]*)[?][^[:space:]]*(/dists/[^[:space:]]*)#\1\2#g; s#(://[^?[:space:]]*)[?][^[:space:]]*#\1#g';

    private const LINES = '/\A\d+:\d+( \d+:\d+)*\z/';

    private const SOURCES_UNREADABLE = '/^(E:|Error:).*(Malformed entry|The list of sources could not be read|Conflicting values set for option|Type .* is not known)/';

    public const STALE_MESSAGE = 'The repository file changed on the server; the list was refreshed, try again.';

    public const BUSY_MESSAGE = 'apt was busy, so repository health was not checked. Try again in a moment.';

    public const UNREADABLE_MESSAGE = 'apt could not read the repository configuration, so repository health was not checked. See the errors below.';

    private const UNREADABLE = ['The list of sources could not be read', 'Malformed entry', 'Conflicting values set for option'];

    private const VITO_KEYRING = '/\A\/etc\/apt\/keyrings\/vito-[a-z0-9-]+\.gpg\z/';

    private const KEY_PATH = '/\A\/[A-Za-z0-9._\/+-]+\z/';

    private const DRY_STATUSES = ['same', 'newer', 'older', 'missing'];

    private const SEVERITY = '(?:E|W|Error|Warning):';

    private const SYSTEM_FILES = [
        '/etc/apt/sources.list',
        '/etc/apt/sources.list.d/ubuntu.sources',
        '/etc/apt/sources.list.d/debian.sources',
    ];

    private const SYSTEM_HOSTS = [
        'archive.ubuntu.com',
        'security.ubuntu.com',
        'ports.ubuntu.com',
        'esm.ubuntu.com',
        'deb.debian.org',
        'security.debian.org',
    ];

    public function __construct(protected Server $server) {}

    /**
     * @param  AptRepository  $repository
     * @return AptRepositoriesResult
     *
     * @throws SSHError
     */
    public function toggle(array $repository, string $hash, bool $enabled): array
    {
        $this->assertTarget($repository, $hash);

        return self::parse($this->server->ssh()->exec(
            view('ssh.os.apt-repository-toggle', [
                'file' => escapeshellarg($repository['file']),
                'hash' => escapeshellarg($hash),
                'format' => $repository['format'],
                'line' => $repository['line'],
                'endLine' => $repository['end_line'],
                'enabledLine' => $repository['enabled_line'],
                'enabled' => $enabled,
            ]),
            $enabled ? 'apt-repository-enable' : 'apt-repository-disable'
        ));
    }

    /**
     * @return AptRepositoriesResult
     *
     * @throws SSHError
     */
    public function add(string $name, string $content, ?string $keyUrl): array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new SSHCommandError('Invalid repository name.');
        }

        return self::parse($this->server->ssh()->exec(
            view('ssh.os.apt-repository-add', [
                'file' => escapeshellarg("/etc/apt/sources.list.d/vito-{$name}.sources"),
                'keyring' => escapeshellarg("/etc/apt/keyrings/vito-{$name}.gpg"),
                'exists' => escapeshellarg("VITO_APT_MSG|vito-{$name}.sources already exists; the repository may already have been added. Refresh the list."),
                'content' => escapeshellarg($content),
                'keyUrl' => $keyUrl !== null ? escapeshellarg($keyUrl) : null,
            ]),
            'apt-repository-add'
        ));
    }

    /**
     * @return AptRepositoriesResult
     *
     * @throws SSHError
     */
    public function addPpa(string $ppa): array
    {
        if (preg_match(self::PPA, $ppa) !== 1) {
            throw new SSHCommandError('Invalid PPA.');
        }

        return self::parse($this->server->ssh()->exec(
            view('ssh.os.apt-repository-add-ppa', [
                'ppa' => escapeshellarg($ppa),
            ]),
            'apt-repository-add-ppa'
        ));
    }

    /**
     * @param  AptRepository  $repository
     * @return AptRepositoriesResult
     *
     * @throws SSHError
     */
    public function remove(array $repository, string $hash): array
    {
        $this->assertTarget($repository, $hash);
        $keyring = $repository['signed_by'] !== null && preg_match(self::VITO_KEYRING, $repository['signed_by']) === 1 ? $repository['signed_by'] : null;

        return self::parse($this->server->ssh()->exec(
            view('ssh.os.apt-repository-remove', [
                'file' => escapeshellarg($repository['file']),
                'hash' => escapeshellarg($hash),
                'format' => $repository['format'],
                'line' => $repository['line'],
                'endLine' => $repository['end_line'],
                'deleteWhenEmpty' => $repository['file'] !== '/etc/apt/sources.list',
                'keyring' => $keyring !== null ? escapeshellarg($keyring) : null,
            ]),
            'apt-repository-remove'
        ));
    }

    /**
     * @param  AptSource  $source
     * @return AptRepositoriesResult
     *
     * @throws SSHError
     */
    public function refreshKey(array $source): array
    {
        return self::parse($this->server->ssh()->exec(
            view('ssh.os.apt-key-refresh', AptSources::escape($source)),
            'apt-key-refresh'
        ));
    }

    /**
     * @param  AptRepository  $repository
     * @param  AptSource  $target
     * @return AptMigrationResult
     *
     * @throws SSHError
     */
    public function checkMigration(array $repository, string $hash, array $target): array
    {
        $this->assertTarget($repository, $hash);

        return self::parseMigration($this->server->ssh()->exec(
            view('ssh.os.apt-source-check', $this->migrationView($repository, $hash, $target)),
            'apt-source-check'
        ), $target);
    }

    /**
     * @param  AptRepository  $repository
     * @param  AptSource  $target
     * @param  array<int, mixed>  $packages
     * @return array{files: array<string, string>, repositories: list<AptRepository>, general_errors: list<string>, keys: array<string, AptKeyring>, codename: ?string, stale: bool, incomplete: bool, unreadable: bool, package_counts: ?AptPackageCounts, truncated: list<string>, rolled_back: bool, restore_failed: bool, message: ?string}
     *
     * @throws SSHError
     */
    public function migrate(array $repository, string $hash, array $target, ?string $targetHash, array $packages): array
    {
        $this->assertTarget($repository, $hash);
        if ($targetHash !== null && preg_match(self::HASH, $targetHash) !== 1) {
            throw new SSHCommandError('Invalid repository target.');
        }
        $checked = [];
        foreach ($packages as $package) {
            if (! is_array($package) || preg_match(OS::PACKAGE_NAME, (string) ($package['name'] ?? '')) !== 1 || preg_match(OS::PACKAGE_VERSION, (string) ($package['installed'] ?? '')) !== 1) {
                throw new SSHCommandError('Invalid checked packages.');
            }
            $checked[] = "{$package['name']} {$package['installed']}";
        }
        $checked = array_values(array_unique($checked));
        sort($checked, SORT_STRING);

        $output = $this->server->ssh()->exec(
            view('ssh.os.apt-source-migrate', [
                ...$this->migrationView($repository, $hash, $target),
                'targetHash' => $targetHash !== null ? escapeshellarg($targetHash) : null,
                'checkedPackages' => escapeshellarg(implode("\n", $checked)),
            ]),
            'apt-source-migrate'
        );

        return [
            ...self::parse($output),
            'rolled_back' => preg_match('/^VITO_APT_ROLLED_BACK$/m', $output) === 1,
            'restore_failed' => preg_match('/^VITO_APT_RESTORE_FAILED$/m', $output) === 1,
            'message' => preg_match_all('/^VITO_APT_MSG\|(.+)$/m', $output, $matches) > 0 ? trim((string) end($matches[1])) : null,
        ];
    }

    /**
     * @param  AptSource  $target
     * @return AptMigrationResult
     */
    public static function parseMigration(string $output, array $target): array
    {
        $stale = false;
        $nolist = false;
        $packages = [];
        $simulation = ['ok' => false, 'errors' => []];
        $update = [];
        $messages = [];
        $block = null;

        foreach (explode("\n", $output) as $raw) {
            $line = rtrim($raw, "\r");

            if (str_starts_with($line, '|')) {
                if ($block === 'update') {
                    $update[] = substr($line, 1);
                } elseif ($block === 'simulation') {
                    $simulation['errors'][] = trim(substr($line, 1));
                }

                continue;
            }

            if ($line === '') {
                continue;
            }

            $block = null;
            $parts = explode('|', $line);

            if ($line === self::STALE) {
                $stale = true;
            } elseif (str_starts_with($line, 'VITO_APT_MSG|')) {
                $messages[] = trim(substr($line, strlen('VITO_APT_MSG|')));
            } elseif ($line === 'VITO_DRY_NOLIST') {
                $nolist = true;
            } elseif ($line === 'VITO_DRY_UPDATE') {
                $block = 'update';
            } elseif ($line === 'VITO_DRY_SIM|ok') {
                $simulation['ok'] = true;
            } elseif ($line === 'VITO_DRY_SIM|fail') {
                $simulation['ok'] = false;
                $block = 'simulation';
            } elseif ($parts[0] === 'VITO_DRY' && count($parts) === 5
                && preg_match(OS::PACKAGE_NAME, $parts[1]) === 1
                && preg_match(OS::PACKAGE_VERSION, $parts[2]) === 1
                && ($parts[3] === '' || preg_match(OS::PACKAGE_VERSION, $parts[3]) === 1)
                && in_array($parts[4], self::DRY_STATUSES, true)
            ) {
                $packages[] = ['name' => $parts[1], 'installed' => $parts[2], 'available' => $parts[3] !== '' ? $parts[3] : null, 'status' => $parts[4]];
            }
        }

        $row = self::repository($target['file'], 'list', 1, 1, 1, null, [
            'types' => ['deb'],
            'uris' => [$target['uri']],
            'suites' => [$target['suite']],
            'components' => self::words($target['components']),
            'architectures' => [],
            'signed_by' => null,
            'enabled' => true,
        ]);
        [$mapped, $general] = self::mapErrors([$row], $update);
        $targetErrors = [...$messages, ...$mapped[0]['errors'], ...array_values(array_filter($general, fn (string $line): bool => preg_match(self::SOURCES_UNREADABLE, $line) === 1))];
        $statuses = array_column($packages, 'status');

        return [
            'stale' => $stale,
            'packages' => $packages,
            'simulation' => ['ok' => $simulation['ok'], 'errors' => array_values(array_filter($simulation['errors']))],
            'target_errors' => $targetErrors,
            'nolist' => $nolist,
            'result' => $nolist || $targetErrors !== [] || ! $simulation['ok'] || in_array('missing', $statuses, true) ? 'blocked' : 'ready',
            'warnings' => array_values(array_map(
                fn (array $package): string => "{$package['name']} stays at {$package['installed']}; the new source only has {$package['available']}.",
                array_filter($packages, fn (array $package): bool => $package['status'] === 'older')
            )),
        ];
    }

    /**
     * @return AptRepositoriesResult
     */
    public static function parse(string $output): array
    {
        $files = [];
        $contents = [];
        $keyrings = [];
        $update = [];
        $current = null;
        $stale = false;
        $codename = null;
        $counts = null;
        $countsDone = false;
        $truncated = [];

        foreach (explode("\n", $output) as $raw) {
            $line = rtrim($raw, "\r");

            if ($line === self::STALE) {
                $stale = true;

                continue;
            }

            if ($line === 'VITO_APT_PKGS_BEGIN') {
                $counts = ['lists' => [], 'counts' => []];
                $countsDone = false;

                continue;
            }

            if ($counts !== null && $line === 'VITO_APT_PKGS_DONE') {
                $countsDone = true;

                continue;
            }

            if ($counts !== null && str_starts_with($line, 'VITO_APT_LIST|')) {
                $key = self::parseCountKey(substr($line, strlen('VITO_APT_LIST|')));
                if ($key !== null) {
                    $counts['lists'][] = $key;
                }

                continue;
            }

            if ($counts !== null && str_starts_with($line, 'VITO_APT_PKGS|')) {
                $parts = explode('|', $line);
                $keys = array_map(self::parseCountKey(...), array_slice($parts, 2));
                if (count($parts) > 2 && ctype_digit($parts[1]) && ! in_array(null, $keys, true)) {
                    $counts['counts'][] = ['count' => (int) $parts[1], 'keys' => array_values(array_filter($keys, 'is_string'))];
                }

                continue;
            }

            if (str_starts_with($line, 'VITO_APT_FILE|')) {
                $parts = explode('|', $line);
                $valid = count($parts) === 3 && preg_match(self::FILE_PATH, $parts[1]) === 1 && preg_match(self::HASH, $parts[2]) === 1;
                $current = $valid ? $parts[1] : false;
                if ($valid) {
                    $files[$parts[1]] = $parts[2];
                    $contents[$parts[1]] = [];
                }

                continue;
            }

            if (str_starts_with($line, 'VITO_APT_KEY|')) {
                $parts = explode('|', $line);
                $valid = count($parts) === 3 && preg_match(self::KEY_PATH, $parts[1]) === 1 && in_array($parts[2], ['ok', 'missing', 'unreadable'], true);
                $current = $valid ? ['key', $parts[1]] : false;
                if ($valid) {
                    $keyrings[$parts[1]] = ['status' => $parts[2], 'lines' => []];
                }

                continue;
            }

            if (str_starts_with($line, 'VITO_APT_TRUNCATED|')) {
                $file = substr($line, strlen('VITO_APT_TRUNCATED|'));
                if (preg_match(self::FILE_PATH, $file) === 1) {
                    $truncated[] = $file;
                }

                continue;
            }

            if (str_starts_with($line, 'VITO_OS_CODENAME|')) {
                $value = substr($line, strlen('VITO_OS_CODENAME|'));
                $codename = preg_match(AptSources::CODENAME, $value) === 1 ? $value : null;

                continue;
            }

            if ($line === 'VITO_APT_UPDATE') {
                $current = true;

                continue;
            }

            if ($current === null || $current === false || ! str_starts_with($line, '|')) {
                continue;
            }

            if ($current === true) {
                $update[] = substr($line, 1);
            } elseif (is_array($current)) {
                $keyrings[$current[1]]['lines'][] = substr($line, 1);
            } else {
                $contents[$current][] = substr($line, 1);
            }
        }

        $repositories = [];
        foreach ($contents as $file => $lines) {
            $entries = str_ends_with($file, '.sources') ? self::parseSources($file, $lines) : self::parseList($file, $lines);
            array_push($repositories, ...$entries);
        }

        [$repositories, $generalErrors] = self::mapErrors($repositories, $update);
        $updateOutput = implode("\n", $update);

        return [
            'files' => $files,
            'repositories' => array_map(fn (array $repository): array => [...$repository, 'key_error' => self::keyError($repository['errors'])], $repositories),
            'general_errors' => $generalErrors,
            'keys' => array_map(self::keyring(...), $keyrings),
            'codename' => $codename,
            'stale' => $stale,
            'incomplete' => str_contains($updateOutput, 'Could not get lock') || str_contains($updateOutput, 'Unable to lock directory'),
            'unreadable' => str_contains($updateOutput, self::UNREADABLE[0]) || str_contains($updateOutput, self::UNREADABLE[1]) || str_contains($updateOutput, self::UNREADABLE[2]),
            'package_counts' => $countsDone ? $counts : null,
            'truncated' => array_values(array_unique($truncated)),
        ];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  AptRepositoriesResult  $result
     * @return array<string, mixed>
     */
    public static function apply(array $stored, array $result): array
    {
        $migration = $stored['migration'] ?? null;
        if (is_array($migration) && ($migration['outcome'] ?? null) !== 'restore_failed' && collect($result['repositories'])->doesntContain(
            fn (array $repository): bool => $repository['file'] === ($migration['file'] ?? null) && $repository['line'] === ($migration['line'] ?? null) && ($repository['uris'][0] ?? null) === ($migration['uri'] ?? null)
        )) {
            unset($stored['migration']);
        }

        return [
            ...$stored,
            'checked_at' => now()->toIso8601String(),
            'health_checked' => ! $result['incomplete'] && ! $result['unreadable'],
            'files' => $result['files'],
            'truncated' => $result['truncated'],
            'general_errors' => $result['general_errors'],
            'repositories' => $result['repositories'],
            'keys' => $result['keys'],
            'codename' => $result['codename'] ?? ($stored['codename'] ?? null),
            'package_counts' => $result['package_counts'] ?? ($stored['package_counts'] ?? null),
        ];
    }

    /**
     * @param  AptRepository  $repository
     */
    public static function installedPackages(array $repository, mixed $counts): ?int
    {
        if (! is_array($counts) || ! $repository['enabled'] || $repository['errors'] !== [] || ! in_array('deb', $repository['types'], true)) {
            return null;
        }

        $lists = array_flip(array_filter($counts['lists'] ?? [], 'is_string'));
        $keys = [];
        foreach ($repository['uris'] as $uri) {
            foreach ($repository['suites'] as $suite) {
                foreach ($repository['components'] === [] ? [''] : $repository['components'] as $component) {
                    $key = self::countKey($uri, $suite, $component);
                    if (isset($lists[$key])) {
                        $keys[$key] = true;
                    }
                }
            }
        }

        if ($keys === []) {
            return null;
        }

        $total = 0;
        foreach ($counts['counts'] ?? [] as $signature) {
            if (is_array($signature) && is_int($signature['count'] ?? null) && is_array($signature['keys'] ?? null)
                && array_intersect_key($keys, array_flip(array_filter($signature['keys'], 'is_string'))) !== []) {
                $total += $signature['count'];
            }
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function holdRestore(array $stored): array
    {
        if (($stored['migration']['outcome'] ?? null) !== 'restore_failed') {
            return $stored;
        }

        return [...$stored, 'status' => SecurityControlStatus::FAILED->value, 'error' => $stored['migration']['message'] ?? null];
    }

    /**
     * @param  AptRepositoriesResult  $result
     */
    public static function notice(array $result): ?string
    {
        return match (true) {
            $result['stale'] => self::STALE_MESSAGE,
            $result['incomplete'] => self::BUSY_MESSAGE,
            $result['unreadable'] => self::UNREADABLE_MESSAGE,
            default => null,
        };
    }

    public static function normalizeUri(string $uri): string
    {
        $uri = (string) preg_replace('/\A(?:mirror|tor)\+/i', '', self::redact(trim($uri)));

        return rtrim((string) preg_replace_callback('/\A([a-z0-9+.-]+:\/\/)([^\/]*)/i', fn (array $match): string => strtolower($match[1].$match[2]), $uri), '/');
    }

    private static function countKey(string $uri, string $suite, string $component): string
    {
        return self::normalizeUri($uri).' '.$suite.' '.$component;
    }

    private static function parseCountKey(string $value): ?string
    {
        return preg_match('/\A(\S+) (\S+) ?(\S*)\z/', $value, $match) === 1 ? self::countKey($match[1], $match[2], $match[3]) : null;
    }

    private static function redact(string $uri): string
    {
        return (string) preg_replace(['/\A([a-z0-9+.-]+:\/\/)[^\/\s]*@/i', '/\?.*\z/s'], ['$1', ''], $uri);
    }

    /**
     * @param  AptRepository  $repository
     *
     * @throws SSHCommandError
     */
    private function assertTarget(array $repository, string $hash): void
    {
        if (
            preg_match(self::FILE_PATH, $repository['file']) !== 1
            || preg_match(self::HASH, $hash) !== 1
            || $repository['line'] < 1
            || $repository['end_line'] < $repository['line']
            || $repository['field_line'] < 1
            || ($repository['enabled_line'] !== null && $repository['enabled_line'] < 1)
        ) {
            throw new SSHCommandError('Invalid repository target.');
        }
    }

    /**
     * @param  AptRepository  $repository
     * @param  AptSource  $target
     * @return array<string, mixed>
     */
    private function migrationView(array $repository, string $hash, array $target): array
    {
        $source = AptSources::escape($target);

        return [
            ...$source,
            'targetFile' => $source['file'],
            'file' => escapeshellarg($repository['file']),
            'hash' => escapeshellarg($hash),
            'copy' => self::copy($repository['file']),
            'targetCopy' => self::copy($target['file']),
            'rekey' => array_map(self::rekey(...), $target['rekey'] ?? []),
            'format' => $repository['format'],
            'line' => $repository['line'],
            'endLine' => $repository['end_line'],
            'deleteWhenEmpty' => $repository['file'] !== '/etc/apt/sources.list',
            'oldMatch' => escapeshellarg((string) preg_replace('/\A[a-z0-9+.-]+:\/\//i', '', self::normalizeUri($repository['uris'][0]))),
            'repoFilter' => escapeshellarg('Repo-URI: '.self::normalizeUri($repository['uris'][0]).'/'),
        ];
    }

    private static function copy(string $file): string
    {
        return $file === '/etc/apt/sources.list' ? '"$T/etc/sources.list"' : '"$T/etc/sources.list.d/'.basename($file).'"';
    }

    /**
     * @param  AptSourceRekey  $entry
     * @return array{file: string, copy: string, hash: string, lines: string, deb822: int}
     *
     * @throws SSHCommandError
     */
    private static function rekey(array $entry): array
    {
        if (preg_match(self::FILE_PATH, $entry['file']) !== 1 || preg_match(self::HASH, $entry['hash']) !== 1 || preg_match(self::LINES, $entry['lines']) !== 1) {
            throw new SSHCommandError('Invalid repository target.');
        }

        return [
            'file' => escapeshellarg($entry['file']),
            'copy' => self::copy($entry['file']),
            'hash' => escapeshellarg($entry['hash']),
            'lines' => escapeshellarg($entry['lines']),
            'deb822' => (int) str_ends_with($entry['file'], '.sources'),
        ];
    }

    /**
     * @param  list<string>  $lines
     * @return list<AptRepository>
     */
    private static function parseList(string $file, array $lines): array
    {
        $repositories = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*(#\s*)?(deb|deb-src)\s+(\[[^\]]*\]\s+)?(\S+)\s+(\S+)((?:\s+[^#\s]\S*)*)/', $line, $match) !== 1 || str_starts_with($match[4], 'cdrom:')) {
                continue;
            }

            $options = [];
            foreach (preg_split('/\s+/', trim($match[3], "[] \t")) ?: [] as $option) {
                if (str_contains($option, '=')) {
                    [$key, $value] = explode('=', $option, 2);
                    $options[strtolower($key)] = $value;
                }
            }

            $repositories[] = self::repository($file, 'list', $index + 1, $index + 1, $index + 1, null, [
                'types' => [$match[2]],
                'uris' => [self::redact($match[4])],
                'suites' => [$match[5]],
                'components' => self::words($match[6]),
                'architectures' => array_values(array_filter(explode(',', $options['arch'] ?? ''))),
                'signed_by' => $options['signed-by'] ?? null,
                'enabled' => $match[1] === '',
            ]);
        }

        return $repositories;
    }

    /**
     * @param  list<string>  $lines
     * @return list<AptRepository>
     */
    private static function parseSources(string $file, array $lines): array
    {
        $paragraphs = [];
        $start = null;
        foreach ([...$lines, ''] as $index => $line) {
            if (trim($line) === '') {
                if ($start !== null) {
                    $paragraphs[] = [$start, $index - 1];
                    $start = null;
                }

                continue;
            }
            $start ??= $index;
        }

        $repositories = [];
        foreach ($paragraphs as [$first, $last]) {
            $fields = [];
            $fieldLines = [];
            $name = null;

            for ($index = $first; $index <= $last; $index++) {
                $line = $lines[$index];

                if (str_starts_with(ltrim($line), '#')) {
                    continue;
                }

                if (preg_match('/^\s/', $line) === 1) {
                    if ($name !== null) {
                        $fields[$name] .= "\n".trim($line);
                    }

                    continue;
                }

                if (preg_match('/^([A-Za-z0-9-]+):(.*)$/', $line, $match) === 1) {
                    $name = strtolower($match[1]);
                    $fields[$name] = trim($match[2]);
                    $fieldLines[$name] = $index + 1;
                }
            }

            $uris = array_values(array_map(self::redact(...), array_filter(self::words($fields['uris'] ?? ''), fn (string $uri): bool => ! str_starts_with($uri, 'cdrom:'))));

            if (! isset($fields['types']) || $uris === []) {
                continue;
            }

            $signedBy = isset($fields['signed-by']) ? trim($fields['signed-by']) : null;

            $repositories[] = self::repository($file, 'sources', $first + 1, $last + 1, $fieldLines['types'], $fieldLines['enabled'] ?? null, [
                'types' => self::words($fields['types']),
                'uris' => $uris,
                'uri_count' => count(self::words($fields['uris'] ?? '')),
                'suites' => self::words($fields['suites'] ?? ''),
                'components' => self::words($fields['components'] ?? ''),
                'architectures' => self::words($fields['architectures'] ?? ''),
                'signed_by' => $signedBy === null || $signedBy === '' ? null : (str_contains($signedBy, 'BEGIN PGP') ? 'inline key' : $signedBy),
                'enabled' => ! in_array(strtolower(trim($fields['enabled'] ?? 'yes')), ['no', 'false', '0', 'off', 'disable', 'without'], true),
            ]);
        }

        return $repositories;
    }

    /**
     * @param  'list'|'sources'  $format
     * @param  array{types: list<string>, uris: list<string>, uri_count?: int, suites: list<string>, components: list<string>, architectures: list<string>, signed_by: ?string, enabled: bool}  $fields
     * @return AptRepository
     */
    private static function repository(string $file, string $format, int $line, int $endLine, int $fieldLine, ?int $enabledLine, array $fields): array
    {
        return [
            'file' => $file,
            'format' => $format,
            'line' => $line,
            'end_line' => $endLine,
            'field_line' => $fieldLine,
            'enabled_line' => $enabledLine,
            ...$fields,
            'owner' => self::owner($file, $fields['uris']),
            'errors' => [],
            'key_error' => null,
        ];
    }

    /**
     * @param  list<string>  $uris
     * @return array{kind: 'system'|'service'|'custom'|'other', label: ?string, distro: bool}
     */
    private static function owner(string $file, array $uris): array
    {
        if (str_starts_with(basename($file), 'vito-')) {
            return ['kind' => 'custom', 'label' => null, 'distro' => false];
        }

        $managed = AptSources::identify(['uris' => $uris]);
        if ($managed !== null) {
            return ['kind' => 'service', 'label' => AptSources::SOURCES[$managed]['label'], 'distro' => false];
        }

        $system = in_array($file, self::SYSTEM_FILES, true);
        $distro = ($system && $file !== '/etc/apt/sources.list') || self::hasSystemHost($uris);

        if ($system || $distro) {
            return ['kind' => 'system', 'label' => null, 'distro' => $distro];
        }

        return ['kind' => 'other', 'label' => null, 'distro' => false];
    }

    /**
     * @param  list<string>  $uris
     */
    private static function hasSystemHost(array $uris): bool
    {
        foreach ($uris as $uri) {
            $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
            foreach (self::SYSTEM_HOSTS as $systemHost) {
                if ($host !== '' && str_ends_with($host, $systemHost)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<AptRepository>  $repositories
     * @param  list<string>  $update
     * @return array{0: list<AptRepository>, 1: list<string>}
     */
    private static function mapErrors(array $repositories, array $update): array
    {
        $general = [];
        $fetched = [];
        $severity = self::SEVERITY;

        foreach ($update as $index => $line) {
            $fetch = false;

            if (preg_match('/^Err:\d+\s+(\S+)\s+(\S+)\s+(.*)$/', $line, $match) === 1) {
                $details = [];
                for ($next = $index + 1; isset($update[$next]) && preg_match('/^\s+\S/', $update[$next]) === 1; $next++) {
                    $details[] = trim($update[$next]);
                }
                $tuple = [$match[1], $match[2], $details !== [] ? implode(' ', $details) : trim($line)];
                $fetch = true;
            } elseif (preg_match("/^{$severity}\s+Failed to fetch\s+(\S+?)\/dists\/(\S+?)\/\S*\s+.*$/", $line, $match) === 1) {
                $tuple = [$match[1], $match[2], trim($line)];
                $fetch = true;
            } elseif (
                preg_match("/^{$severity}\s+The repository '(\S+)\s+(\S+)\s+(?:In)?Release'.*$/", $line, $match) === 1
                || preg_match("/^{$severity}\s.*?GPG error:\s+(\S+)\s+(\S+)\s+(?:In)?Release:/", $line, $match) === 1
                || preg_match("/^{$severity}\s.*?OpenPGP signature verification failed:\s+(\S+)\s+(\S+)\s+(?:In)?Release:/", $line, $match) === 1
            ) {
                $tuple = [$match[1], $match[2], trim($line)];
            } else {
                if (preg_match("/^{$severity}\s/", $line) === 1 && ! str_contains($line, 'Some index files failed to download')) {
                    $general[] = trim($line);
                }

                continue;
            }

            [$uri, $suite, $message] = $tuple;
            $uri = self::normalizeUri($uri);
            $mapped = false;
            foreach ($repositories as $key => $repository) {
                if (! $repository['enabled'] || ! in_array($suite, $repository['suites'], true)) {
                    continue;
                }

                foreach ($repository['uris'] as $repositoryUri) {
                    if (self::normalizeUri($repositoryUri) !== $uri) {
                        continue;
                    }

                    if (! $fetch || ! isset($fetched["{$key}|{$suite}"])) {
                        $repositories[$key]['errors'] = array_values(array_unique([...$repository['errors'], $message]));
                    }
                    if ($fetch) {
                        $fetched["{$key}|{$suite}"] = true;
                    }
                    $mapped = true;

                    break;
                }
            }

            if (! $mapped && ! str_starts_with($line, 'Err:')) {
                $general[] = $message;
            }
        }

        return [$repositories, array_values(array_unique($general))];
    }

    /**
     * @param  list<string>  $errors
     * @return 'expired'|'missing'|'invalid'|null
     */
    private static function keyError(array $errors): ?string
    {
        $signature = array_filter($errors, fn (string $error): bool => preg_match('/GPG error|signature|NO_PUBKEY|EXPKEYSIG|KEYEXPIRED|is not signed|public key|Missing key|sqv|Signing key/i', $error) === 1);

        return match (true) {
            $signature === [] => null,
            preg_grep('/EXPKEYSIG|KEYEXPIRED|expired/i', $signature) !== [] => 'expired',
            preg_grep('/NO_PUBKEY|public key is not available|Missing key/i', $signature) !== [] => 'missing',
            default => 'invalid',
        };
    }

    /**
     * @param  array{status: 'ok'|'missing'|'unreadable', lines: list<string>}  $block
     * @return AptKeyring
     */
    private static function keyring(array $block): array
    {
        $keys = [];
        $awaitingFingerprint = false;

        foreach ($block['lines'] as $line) {
            $fields = array_pad(explode(':', $line), 12, '');
            $expires = $fields[6] !== '' ? (int) $fields[6] : null;
            $signs = str_contains($fields[11], 's') && $fields[1] !== 'r';

            if ($fields[0] === 'pub') {
                $keys[] = ['fingerprint' => null, 'expires' => $expires, 'signing' => $signs ? [$expires] : []];
                $awaitingFingerprint = true;
            } elseif ($fields[0] === 'sub' && $keys !== []) {
                if ($signs) {
                    $keys[array_key_last($keys)]['signing'][] = $expires;
                }
                $awaitingFingerprint = false;
            } elseif ($fields[0] === 'fpr' && $awaitingFingerprint && $keys !== []) {
                $keys[array_key_last($keys)]['fingerprint'] = $fields[9];
                $awaitingFingerprint = false;
            }
        }

        if ($block['status'] !== 'ok' || $keys === []) {
            return ['status' => $block['status'] === 'ok' ? 'unreadable' : $block['status'], 'fingerprints' => [], 'expires_at' => null];
        }

        $latest = fn (array $expiries): ?int => in_array(null, $expiries, true) ? null : (int) max($expiries);
        $earliest = fn (?int $a, ?int $b): ?int => $a === null ? $b : ($b === null ? $a : min($a, $b));
        $expiry = $latest(array_map(fn (array $key): ?int => $earliest($key['expires'], $key['signing'] === [] ? $key['expires'] : $latest($key['signing'])), $keys));

        return [
            'status' => 'ok',
            'fingerprints' => array_values(array_filter(array_column($keys, 'fingerprint'), fn (?string $fingerprint): bool => is_string($fingerprint) && preg_match('/\A[A-F0-9]{40}\z/', $fingerprint) === 1)),
            'expires_at' => $expiry !== null ? Carbon::createFromTimestamp($expiry)->toIso8601String() : null,
        ];
    }

    /**
     * @return list<string>
     */
    private static function words(string $value): array
    {
        return preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
