<?php

namespace App\Helpers;

use App\Exceptions\SSHAuthenticationError;
use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHConnectionError;
use App\Exceptions\SSHError;
use App\Models\Server;
use App\Models\ServerLog;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use RuntimeException;
use Throwable;

class SSH
{
    public const MAX_OUTPUT_BYTES = 33554432;

    public Server $server;

    public ?ServerLog $log = null;

    protected SSH2|SFTP|null $connection = null;

    protected string $user = '';

    protected ?string $asUser = null;

    /** @var array<string, string> */
    protected array $variables = [];

    protected string $publicKey;

    protected PrivateKey $privateKey;

    protected ?string $logDisk = null;

    protected ?string $logPath = null;

    /** @var ?\Closure(string): void */
    protected ?\Closure $logOutputCallback = null;

    public function init(Server $server, ?string $asUser = null): self
    {
        $this->connection = null;
        $this->log = null;
        $this->asUser = null;
        $this->variables = [];
        $this->server = $server->refresh();
        $this->user = $server->getSshUser();
        if ($asUser && $asUser !== $server->getSshUser()) {
            $this->asUser = $asUser;
        }
        $this->privateKey = PublicKeyLoader::loadPrivateKey(
            (string) file_get_contents($this->server->sshKey()['private_key_path'])
        );

        return $this;
    }

    public function usingKey(string $privateKeyPath): self
    {
        $this->connection = null;
        $this->privateKey = PublicKeyLoader::loadPrivateKey((string) file_get_contents($privateKeyPath));

        return $this;
    }

    public function publicKey(): string
    {
        return $this->privateKey->getPublicKey()->toString('OpenSSH');
    }

    private function ensureLog(?string $log, ?int $siteId = null): void
    {
        if (! $this->log instanceof ServerLog && $log && ! $this->logDisk && ! $this->logPath) {
            $this->log = ServerLog::newLog($this->server, $log);
            if ($siteId !== null && $siteId !== 0) {
                $this->log->forSite($siteId);
            }
            $this->log->save();
        }
    }

    private function ensureSftp(): SFTP
    {
        if (! $this->connection instanceof SFTP) {
            $this->connect(true);
        }

        if (! $this->connection instanceof SFTP) {
            throw new RuntimeException('Connection is not established!');
        }

        return $this->connection;
    }

    protected function writeOutput(string $chunk): void
    {
        if ($this->logDisk && $this->logPath) {
            Storage::disk($this->logDisk)->append($this->logPath, $chunk);
            if ($this->logOutputCallback) {
                ($this->logOutputCallback)($chunk);
            }
        } else {
            $this->log?->writeOutput($chunk);
        }
    }

    protected function writeMessage(string $message): void
    {
        if ($this->logDisk && $this->logPath) {
            $this->writeOutput($message);
        } else {
            $this->log?->write($message);
        }
    }

    public function setLog(?ServerLog $log): self
    {
        $this->log = $log;

        return $this;
    }

    /**
     * @param  ?\Closure(string): void  $outputCallback
     */
    public function useLog(string $disk, string $path, ?\Closure $outputCallback = null): self
    {
        $this->logDisk = $disk;
        $this->logPath = $path;
        $this->logOutputCallback = $outputCallback;

        return $this;
    }

    public function clearLog(): self
    {
        $this->logDisk = null;
        $this->logPath = null;
        $this->logOutputCallback = null;

        return $this;
    }

    public function asUser(?string $user): self
    {
        $this->asUser = $user;

        return $this;
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function variables(array $variables): self
    {
        $this->variables = $variables;

        return $this;
    }

    /**
     * @throws SSHConnectionError
     */
    public function connect(bool $sftp = false): void
    {
        $ip = $this->server->ip;
        if (str($ip)->contains(':')) {
            $ip = '['.$ip.']';
        }
        try {
            if ($sftp) {
                $this->connection = new SFTP($ip, $this->server->port);
            } else {
                $this->connection = new SSH2($ip, $this->server->port);
            }

            $login = $this->connection->login($this->user, $this->privateKey);

            if (! $login) {
                throw new SSHAuthenticationError('Error authenticating');
            }
        } catch (Throwable $e) {
            Log::error('Error connecting', [
                'msg' => $e->getMessage(),
            ]);
            throw new SSHConnectionError($e->getMessage(), previous: $e);
        }
    }

    /**
     * @throws SSHError
     */
    public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
    {
        $this->ensureLog($log, $siteId);

        try {
            if (! $this->connection instanceof SSH2) {
                $this->connect();
            }
        } catch (Throwable $e) {
            $this->writeMessage($e->getMessage());
            throw new SSHConnectionError($e->getMessage());
        }

        try {
            $envPrefix = '';
            foreach ($this->variables as $key => $value) {
                $envPrefix .= sprintf('export %s=%s; ', $key, escapeshellarg($value));
            }
            $command = $envPrefix.'set -e; '.$command;
            if ($this->asUser !== null && $this->asUser !== '' && $this->asUser !== '0') {
                do {
                    $delimiter = 'VITO_SSH_'.Str::random(32);
                } while (str_contains($command, $delimiter));
                $command = 'sudo -u '.escapeshellarg($this->asUser)." bash -s <<'".$delimiter."'\n"
                    ."cd ~ || { echo 'VITO_SSH_ERROR: failed to cd to home directory' >&2; exit 1; }\n".$command."\n".$delimiter;
            }

            $this->connection->setTimeout($timeout);
            $output = '';
            $bytes = 0;
            $this->connection->exec($command, function (string $out) use (&$output, &$bytes, $stream, $streamCallback): bool {
                $bytes += strlen($out);
                if ($bytes > static::MAX_OUTPUT_BYTES) {
                    return true;
                }

                $this->writeOutput($out);

                if ($stream === true) {
                    /** @var callable $streamCallback */
                    return $streamCallback($out) === true;
                }

                $output .= $out;

                return false;
            });
            if ($bytes > static::MAX_OUTPUT_BYTES) {
                throw new SSHCommandError(
                    message: 'SSH command output exceeded '.static::MAX_OUTPUT_BYTES.' bytes and was stopped',
                    log: $this->log
                );
            }
            if ($stream === true) {
                return '';
            }
            if ($this->connection->getExitStatus() !== 0 || Str::contains($output, 'VITO_SSH_ERROR')) {
                throw new SSHCommandError(
                    message: 'SSH command failed with an error',
                    log: $this->log
                );
            }

            return $output;
        } catch (Throwable $e) {
            Log::error('Error executing command', [
                'msg' => $e->getMessage(),
                'log' => $this->log,
            ]);
            $this->writeMessage($e->getMessage());
            throw new SSHCommandError(
                message: $e->getMessage(),
                log: $this->log
            );
        }
    }

    /**
     * @throws Throwable
     */
    public function upload(string $local, string $remote, ?string $owner = null, ?string $log = null, ?int $siteId = null, string $permission = '644'): void
    {
        $this->ensureLog($log, $siteId);
        $sftp = $this->ensureSftp();

        $tmpName = Str::random(10).strtotime('now');
        $tempPath = home_path($this->user).'/'.$tmpName;

        $sftp->put($tempPath, $local, SFTP::SOURCE_LOCAL_FILE);

        $this->exec(sprintf('chmod %s %s && sudo mv %s %s', $permission, $tempPath, $tempPath, $remote));
        if ($owner === null || $owner === '' || $owner === '0') {
            $owner = $this->user;
        }
        $this->exec(sprintf('sudo chown %s:%s %s', $owner, $owner, $remote));
        $this->exec(sprintf('sudo chmod %s %s', $permission, $remote));
    }

    /**
     * @throws Throwable
     */
    public function download(string $local, string $remote, ?string $log = null, ?int $siteId = null): void
    {
        $this->ensureLog($log, $siteId);
        $sftp = $this->ensureSftp();

        $sftp->get($remote, $local);
    }

    public function connectToSftp(string $host, int $port, string $username, string $password): self
    {
        $this->connection = new SFTP(str_contains($host, ':') ? '['.trim($host, '[]').']' : $host, $port);
        if (! $this->connection->login($username, $password)) {
            throw new SSHAuthenticationError('Unable to authenticate with SFTP storage.');
        }

        return $this;
    }

    /**
     * @throws SSHError
     */
    public function fileSize(string $remote): ?int
    {
        $sftp = $this->ensureSftp();
        $this->setDownloadReadTimeout($sftp);
        $sftp->clearStatCache();
        if (! $sftp->is_file($remote)) {
            if ($sftp->isTimeout()) {
                throw new SSHError('Timed out while checking the backup file.');
            }

            return null;
        }
        $size = $sftp->filesize($remote);

        return $size === false ? null : (int) $size;
    }

    /**
     * Stream an SFTP file in chunks without creating a temporary copy or
     * holding the complete archive in PHP memory.
     *
     * @param  callable(string): void  $onChunk
     *
     * @throws SSHError
     */
    public function streamDownload(string $remote, callable $onChunk, int $expectedSize): void
    {
        $sftp = $this->ensureSftp();
        $this->setDownloadReadTimeout($sftp);
        $bytes = 0;
        $downloaded = $sftp->get($remote, static function (string $chunk) use ($onChunk, &$bytes): void {
            $bytes += strlen($chunk);
            $onChunk($chunk);
        });

        if ($downloaded === false || $bytes !== $expectedSize) {
            throw new SSHError('Failed to stream the complete backup file.');
        }
    }

    private function setDownloadReadTimeout(SFTP $sftp): void
    {
        $sftp->setTimeout(max(1, (int) config('core.backup_download_read_timeout', 60)));
    }

    /**
     * @throws SSHError
     */
    public function write(string $remotePath, string|View $content, ?string $owner = null, ?string $log = null, ?int $siteId = null): void
    {
        $tmpName = Str::random(10).strtotime('now');

        try {
            /** @var FilesystemAdapter $storageDisk */
            $storageDisk = Storage::disk('local');
            $storageDisk->put($tmpName, $content);
            $tmpRemotePath = '/tmp/'.$tmpName;
            $this->upload($storageDisk->path($tmpName), $tmpRemotePath, $owner, $log, $siteId, '600');
            $this->asUser($owner)->exec(
                view('ssh.os.write-file', [
                    'tmpPath' => $tmpRemotePath,
                    'path' => $remotePath,
                ])
            );
        } catch (Throwable $e) {
            throw new SSHCommandError(
                message: $e->getMessage()
            );
        } finally {
            if (Storage::disk('local')->exists($tmpName)) {
                Storage::disk('local')->delete($tmpName);
            }
        }
    }

    /**
     * @throws Exception
     */
    public function disconnect(): void
    {
        if ($this->connection instanceof SSH2) {
            $this->connection->disconnect();
            $this->connection = null;
        }
    }

    /**
     * @throws Exception
     */
    public function __destruct()
    {
        $this->disconnect();
    }
}
