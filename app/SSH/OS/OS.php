<?php

namespace App\SSH\OS;

use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\Server;
use App\Models\ServerLog;
use RuntimeException;

/**
 * @phpstan-import-type AptRepositoriesResult from AptRepositories
 */
class OS
{
    public const FILE_NOT_FOUND = 'VITO_NO_FILE';

    public const READ_LIMIT = 1048576;

    public const KEY_READ_LIMIT = 16384;

    public const SCAN_LIMIT = 16777216;

    public const PACKAGE_NAME = '/\A[a-z0-9][a-z0-9+.\-]+(:[a-z0-9]+)?\z/';

    public const PACKAGE_VERSION = '/\A[A-Za-z0-9][A-Za-z0-9.+~:\-]*\z/';

    public const KERNEL_PACKAGE = '^linux-(image|headers|modules|modules-extra|generic|virtual|lowlatency|hwe|tools|cloud-tools|aws|azure|gcp|oracle|kvm)';

    private const SHELL_IDENTIFIER = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    public function __construct(protected Server $server) {}

    private function assertShellIdentifier(string $name): void
    {
        if (preg_match(self::SHELL_IDENTIFIER, $name) !== 1) {
            throw new RuntimeException('Refusing to emit shell statement with unsafe identifier.');
        }
    }

    /**
     * @throws SSHError
     */
    public function waitForBoot(int $timeout = 300): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.wait-for-boot', [
                'timeout' => $timeout,
                'isDebian' => $this->server->os->isDebian(),
            ]),
            'wait-for-boot'
        );
    }

    /**
     * @throws SSHError
     */
    public function installDependencies(): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.install-dependencies', [
                'name' => $this->server->creator->name,
                'email' => $this->server->creator->email,
                'isDebian' => $this->server->os->isDebian(),
                'aptSource' => AptSources::view($this->server, 'mise'),
            ]),
            'install-dependencies'
        );
    }

    /**
     * @param  array<string, string>  $packages
     * @param  array<string, string>  $kernelPackages
     * @return array{upgraded: int, kernel_upgraded: int, reboot_required: bool, skipped: array<string, string>}
     *
     * @throws SSHError
     */
    public function upgrade(array $packages = [], array $kernelPackages = []): array
    {
        foreach ([...$packages, ...$kernelPackages] as $package => $version) {
            if (preg_match(self::PACKAGE_NAME, (string) $package) !== 1 || preg_match(self::PACKAGE_VERSION, $version) !== 1) {
                throw new SSHCommandError('Invalid package name or version.');
            }
        }

        $pinned = fn (array $list): string => implode(' ', array_map(fn (int|string $name, string $version): string => escapeshellarg((string) $name.'='.$version), array_keys($list), $list));
        $names = fn (array $list): string => implode(' ', array_map(fn (int|string $name): string => escapeshellarg((string) $name), array_keys($list)));

        $result = $this->server->ssh()->exec(
            view('ssh.os.upgrade', [
                'packages' => $pinned($packages),
                'packageNames' => $names($packages),
                'kernelPackages' => $pinned($kernelPackages),
                'kernelPackageNames' => $names($kernelPackages),
                'isDebian' => $this->server->os->isDebian(),
            ]),
            'upgrade'
        );

        $skipped = [];
        preg_match_all('/^Skipped package:([^|\s]+)\|(.+)$/m', $result, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $skipped[$match[1]] ??= trim($match[2]);
        }

        return [
            'upgraded' => max(str($result)->after('Packages upgraded:')->trim()->toInteger(), 0),
            'kernel_upgraded' => max(str($result)->after('Kernel upgraded:')->trim()->toInteger(), 0),
            'skipped' => $skipped,
            'reboot_required' => str($result)->after('Reboot required:')->trim()->toInteger() === 1,
        ];
    }

    /**
     * @return array{updates: int, kernel: int, classified: bool, available: bool, packages: list<array{name: string, current: string, candidate: string, security: bool, kind: 'regular'|'held_back'|'kernel'}>, repositories: AptRepositoriesResult}
     *
     * @throws SSHError
     */
    public function availableUpdates(): array
    {
        $result = $this->server->ssh()->exec(
            view('ssh.os.available-updates'),
            'check-available-updates'
        );

        preg_match_all('/^VITO_PKG\|([^|]+)\|([^|]*)\|([^|]*)\|([^|]*)\|(regular|held_back|kernel)$/m', $result, $matches, PREG_SET_ORDER);

        $packages = [];
        foreach ($matches as $match) {
            if (preg_match(self::PACKAGE_NAME, $match[1]) !== 1) {
                continue;
            }

            $packages[] = [
                'name' => $match[1],
                'current' => $match[2],
                'candidate' => $match[3],
                'security' => str_contains($match[4], '-security'),
                'kind' => $match[5],
            ];
        }

        return [
            'updates' => preg_match('/^Available updates:\s*(\d+)\s*$/m', $result, $updates) === 1 ? (int) $updates[1] : 0,
            'kernel' => preg_match('/^Kernel updates:\s*(\d+)\s*$/m', $result, $kernel) === 1 ? (int) $kernel[1] : 0,
            'classified' => preg_match('/^Packages classified:0\s*$/m', $result) !== 1,
            'available' => preg_match('/^VITO_PACKAGES_UNAVAILABLE\s*$/m', $result) !== 1,
            'packages' => $packages,
            'repositories' => AptRepositories::parse($result),
        ];
    }

    /**
     * @throws SSHError
     */
    public function createUser(string $user, string $password, string $key, bool $clearKeys = false): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.create-user', [
                'user' => $user,
                'password' => $password,
                'key' => $key,
                'clearKeys' => $clearKeys,
            ]),
            'create-user'
        );
    }

    /**
     * @throws SSHError
     */
    public function createIsolatedUser(string $user, string $password, ?int $siteId = null): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.create-isolated-user', [
                'user' => $user,
                'serverUser' => $this->server->getSshUser(),
                'password' => $password,
                'key' => escapeshellarg(trim($this->server->sshKey()['public_key'])),
            ]),
            'create-isolated-user',
            $siteId
        );
    }

    /**
     * @throws SSHError
     */
    public function deleteIsolatedUser(string $user): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.delete-isolated-user', [
                'user' => $user,
                'serverUser' => $this->server->getSshUser(),
            ]),
            'delete-isolated-user'
        );
    }

    /**
     * @throws SSHError
     */
    public function getPublicKey(string $user): string
    {
        $key = $this->server->ssh()->exec(
            view('ssh.os.read-file', [
                'path' => '/home/'.$user.'/.ssh/id_rsa.pub',
                'limit' => self::KEY_READ_LIMIT,
            ]),
            'get-public-key'
        );

        if (trim($key) === '') {
            throw new SSHCommandError(message: 'Failed to read the public key for '.$user);
        }

        return $this->publicKey($key);
    }

    /**
     * @throws SSHError
     */
    public function deploySSHKey(string $key, string $user): void
    {
        $this->server->ssh($user)->exec(
            view('ssh.os.deploy-ssh-key', [
                'key' => str_replace(["\r", "\n"], ' ', trim($key)),
            ]),
            'deploy-ssh-key'
        );
    }

    /**
     * @throws SSHError
     */
    public function deleteSSHKey(string $key, string $user): void
    {
        $material = preg_split('/\s+/', trim($key))[1] ?? '';

        if (preg_match('/^AAAA[A-Za-z0-9+\/]+={0,3}$/', $material) !== 1) {
            throw new SSHCommandError(message: 'Invalid SSH public key');
        }

        $this->server->ssh($user)->exec(
            view('ssh.os.delete-ssh-key', [
                'material' => $material,
            ]),
            'delete-ssh-key'
        );
    }

    /**
     * @throws SSHError
     */
    public function generateSSHKey(string $name, ?string $user = null, ?int $siteId = null): void
    {
        $this->server->ssh($user)->exec(
            view('ssh.os.generate-ssh-key', [
                'name' => $name,
            ]),
            'generate-ssh-key',
            $siteId
        );
    }

    /**
     * @throws SSHError
     */
    public function readSSHKey(string $name, ?string $user = null, ?int $siteId = null): string
    {
        return $this->publicKey($this->server->ssh($user)->exec(
            view('ssh.os.read-ssh-key', [
                'name' => $name,
                'limit' => self::KEY_READ_LIMIT,
            ]),
            'read-ssh-key',
            $siteId
        ));
    }

    /**
     * @throws SSHCommandError
     */
    private function publicKey(string $output): string
    {
        if (strlen($output) > self::KEY_READ_LIMIT || str_contains(trim($output), "\n")) {
            throw new SSHCommandError(message: 'The SSH public key is invalid or too large');
        }

        return $output;
    }

    /**
     * @throws SSHError
     */
    public function reboot(): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.reboot'),
            'reboot'
        );
    }

    /**
     * @deprecated
     *
     * @throws SSHError
     */
    public function editFileAs(string $path, string $user, ?string $content = null): void
    {
        $sudo = $user === 'root';
        $actualUser = $sudo ? $this->server->getSshUser() : $user;

        $this->server->ssh($actualUser)->exec(
            view('ssh.os.edit-file', [
                'path' => $path,
                'content' => $content,
                'sudo' => $sudo,
            ]),
            'edit-file'
        );
    }

    /**
     * @throws SSHError
     */
    public function readFile(string $path): string
    {
        $content = $this->server->ssh()->exec(
            view('ssh.os.read-file', [
                'path' => $path,
                'limit' => self::READ_LIMIT,
            ])
        );

        if (strlen($content) > self::READ_LIMIT) {
            throw new SSHCommandError(message: 'The file is larger than '.self::READ_LIMIT.' bytes');
        }

        return trim($content);
    }

    /**
     * @throws SSHError
     */
    public function tail(string $path, int $lines, ?string $user = null): string
    {
        return $this->server->ssh()->exec(
            view('ssh.os.tail', [
                'path' => $path,
                'lines' => $lines,
                'user' => $user,
                'bytes' => self::READ_LIMIT,
            ])
        );
    }

    /**
     * @param  array<string, mixed>  $variables
     *
     * @throws SSHError
     */
    public function runScript(
        string $path,
        string $script,
        ?ServerLog $serverLog,
        ?string $user = null,
        ?array $variables = [],
        ?array $aliases = []
    ): ServerLog {
        $ssh = $this->server->ssh($user);
        if ($serverLog instanceof ServerLog) {
            $ssh->setLog($serverLog);
        }
        $command = "set -e\n";
        $command .= "set -o pipefail\n";
        $command .= "shopt -s expand_aliases\n";
        if ($aliases !== null && $aliases !== []) {
            foreach ($aliases as $key => $alias) {
                $this->assertShellIdentifier((string) $key);
                $command .= sprintf("alias %s=%s\n", $key, escapeshellarg((string) $alias));
            }
        }
        if ($variables !== null && $variables !== []) {
            foreach ($variables as $key => $variable) {
                $this->assertShellIdentifier((string) $key);
                $command .= sprintf("export %s=%s\n", $key, escapeshellarg((string) $variable));
            }
        }
        $command .= view('ssh.os.run-script', [
            'path' => $path,
            'script' => $script,
        ]);

        $ssh->exec($command, 'run-script');

        /** @var ServerLog $log */
        $log = $ssh->log;

        return $log;
    }

    /**
     * @throws SSHError
     */
    public function download(string $url, string $path): string
    {
        return $this->server->ssh()->exec(
            view('ssh.os.download', [
                'url' => $url,
                'path' => $path,
            ]),
            'download'
        );
    }

    /**
     * @throws SSHError
     */
    public function extract(string $path, ?string $destination = null, ?string $user = null): void
    {
        $this->server->ssh($user)->exec(
            view('ssh.os.extract', [
                'path' => $path,
                'destination' => $destination,
            ]),
            'extract'
        );
    }

    /**
     * @throws SSHError
     */
    public function cleanup(): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.cleanup'),
            'cleanup'
        );
    }

    /**
     * @return array<string, string|bool|null>
     *
     * @throws SSHError
     */
    public function resourceInfo(): array
    {
        $info = $this->server->ssh()->exec(
            command: view('ssh.os.resource-info', ['isDebian' => $this->server->os->isDebian()]),
            timeout: 5,
        );

        $values = [];
        foreach (preg_split('/\R/', $info) ?: [] as $line) {
            if (preg_match('/^([a-z_]+):(.*)$/', trim($line), $matches) === 1) {
                $values[$matches[1]] = trim($matches[2]);
            }
        }

        $nullIfEmpty = fn (string $key): ?string => ($values[$key] ?? '') === '' ? null : $values[$key];

        [$cpuUsage, $cpuSteal] = array_pad(explode('|', $values['cpu_usage_and_steal'] ?? ''), 2, '');

        return [
            'load' => $values['load'] ?? '',
            'memory_total' => $values['memory_total'] ?? '',
            'memory_used' => $values['memory_used'] ?? '',
            'memory_free' => $values['memory_free'] ?? '',
            'disk_total' => $values['disk_total'] ?? '',
            'disk_used' => $values['disk_used'] ?? '',
            'disk_free' => $values['disk_free'] ?? '',
            'cpu_cores' => $nullIfEmpty('cpu_cores'),
            'cpu_physical_cores' => $nullIfEmpty('cpu_physical_cores'),
            'cpu_usage_percent' => $cpuUsage === '' ? null : $cpuUsage,
            'cpu_per_core_usage_percent' => null,
            'cpu_steal_percent' => $cpuSteal === '' ? null : $cpuSteal,
            'swap_total' => $nullIfEmpty('swap_total'),
            'swap_used' => $nullIfEmpty('swap_used'),
            'swap_free' => $nullIfEmpty('swap_free'),
            'swap_used_percent' => $nullIfEmpty('swap_used_percent'),
            'oom_kill_count' => $nullIfEmpty('oom_kill_count'),
            'uptime_seconds' => $nullIfEmpty('uptime_seconds'),
            'reboot_required' => ($values['reboot_required'] ?? '0') === '1',
        ];
    }

    /**
     * @throws SSHError
     */
    public function deleteFile(string $path, ?string $user = null): void
    {
        $this->server->ssh($user)->exec(
            view('ssh.os.delete-file', [
                'path' => $path,
            ]),
            'delete-file'
        );
    }

    /**
     * @throws SSHError
     */
    public function ls(string $path, ?string $user = null): string
    {
        return $this->server->ssh($user)->exec('ls -la '.$path);
    }

    /**
     * @throws SSHError
     */
    public function write(string $path, string $content, ?string $user = null): void
    {
        $this->server->ssh()->write(
            $path,
            $content,
            $user,
            'write-file'
        );
    }

    /**
     * @throws SSHError
     */
    public function mkdir(string $path, ?string $user = null): string
    {
        return $this->server->ssh($user)->exec('mkdir -p '.$path);
    }

    /**
     * @throws SSHError
     */
    public function compress(string $sourcePath, string $zipPath): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.compress', [
                'sourcePath' => $sourcePath,
                'zipPath' => $zipPath,
            ]),
            'compress'
        );
    }

    /**
     * @throws SSHError
     */
    public function extractArchive(string $backupPath, string $restorePath, ?string $owner = null, ?string $permissions = null): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.extract-archive', [
                'backupPath' => $backupPath,
                'restorePath' => $restorePath,
                'owner' => $owner ?? $this->server->getSshUser().':'.$this->server->getSshUser(),
                'permissions' => $permissions,
            ]),
            'extract-archive'
        );
    }

    /**
     * @throws SSHError
     */
    public function clearFile(string $path, ?string $user = null): void
    {
        $this->server->ssh()->exec(
            view('ssh.os.clear-file', [
                'path' => $path,
                'user' => $user,
            ]),
            'clear-file'
        );
    }
}
