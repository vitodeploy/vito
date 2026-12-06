<?php

namespace App\SSH\OS;

use App\DTOs\GitCloneDTO;
use App\Exceptions\SSHError;
use App\Models\Site;
use App\SourceControlProviders\HasSshHostname;
use App\SourceControlProviders\SourceControlProvider;
use RuntimeException;

class Git
{
    private const string PLAIN_HOST = '/\A[a-zA-Z0-9.-]+\z/';

    /**
     * @throws SSHError
     */
    public function clone(Site $site, ?string $path = null, ?string $commit = null): void
    {
        $usesToken = $site->sourceControl?->isGithubApp() ?? false;

        $this->cloneRepository(new GitCloneDTO(
            server: $site->server,
            user: $site->user ?? $site->server->getSshUser(),
            repoUrl: (string) $site->getFullRepositoryUrl(),
            branch: (string) $site->branch,
            path: $path ?? $site->path,
            keyName: $site->getSshKeyName(),
            port: $site->sourceControl?->provider()->getSshPort() ?? 22,
            usesToken: $usesToken,
            variables: $usesToken ? $site->environmentVariables() : [],
            commit: $commit,
            siteId: $site->id,
            sshHostname: self::providerSshHostname($site->sourceControl?->provider()),
        ));
    }

    /**
     * @throws SSHError
     */
    public function cloneRepository(GitCloneDTO $target): void
    {
        $target->server->ssh($target->user)->setLog($target->log)->variables($target->variables)->exec(
            view('ssh.git.clone', [
                'host' => $this->sshHost($target->repoUrl, $target->keyName, $target->usesToken),
                'hostname' => $this->sshHostname($target->sshHostname),
                'repo' => escapeshellarg($target->repoUrl),
                'path' => escapeshellarg($target->path),
                'branch' => escapeshellarg($target->branch),
                'key' => $target->keyName,
                'port' => $target->port,
                'usesToken' => $target->usesToken,
            ]),
            'clone-repository',
            $target->siteId
        );

        if ($target->commit !== null) {
            $target->server->ssh($target->user)->setLog($target->log)->variables($target->variables)->exec(
                view('ssh.git.checkout-commit', [
                    'path' => escapeshellarg($target->path),
                    'commit' => escapeshellarg($target->commit),
                ]),
                'checkout-commit',
                $target->siteId
            );
        }
    }

    /**
     * @throws SSHError
     */
    public function checkout(Site $site, ?string $path = null): void
    {
        $site->server->ssh($site->user)->exec(
            view('ssh.git.checkout', [
                'path' => escapeshellarg((string) ($path ?? $site->path)),
                'branch' => escapeshellarg((string) $site->branch),
            ]),
            'checkout-branch',
            $site->id
        );
    }

    /**
     * @throws SSHError
     */
    public function fetchOrigin(Site $site, ?string $path = null): void
    {
        $this->refreshSshHost($site);
        $ssh = $site->server->ssh($site->user);

        if ($site->sourceControl?->isGithubApp()) {
            $ssh = $ssh->variables($site->environmentVariables());
        }

        $ssh->exec(
            view('ssh.git.fetch-origin', [
                'path' => escapeshellarg((string) ($path ?? $site->path)),
            ]),
            'fetch-origin',
            $site->id
        );
    }

    /**
     * @throws SSHError
     */
    public function setRemote(Site $site, string $newRepoUrl): void
    {
        $usesToken = $site->sourceControl?->isGithubApp() ?? false;
        $ssh = $site->server->ssh($site->user);

        if ($usesToken) {
            $ssh = $ssh->variables($site->environmentVariables());
        }

        $ssh->exec(
            view('ssh.git.set-remote', [
                ...$this->siteSshHost($site, $newRepoUrl, $usesToken),
                'path' => escapeshellarg((string) $site->path),
                'newRepoUrl' => escapeshellarg($newRepoUrl),
                'usesToken' => $usesToken,
            ]),
            'set-remote',
            $site->id
        );
    }

    /**
     * @throws SSHError
     */
    public function refreshSshHost(Site $site): void
    {
        $repoUrl = $site->getFullRepositoryUrl();
        if ($repoUrl === null || $site->sourceControl?->isGithubApp() || self::providerSshHostname($site->sourceControl?->provider()) === null) {
            return;
        }

        $site->server->ssh($site->user)->exec(
            view('ssh.git.ssh-host', $this->siteSshHost($site, $repoUrl, false)),
            'refresh-ssh-host',
            $site->id
        );
    }

    /**
     * @return array{host: string, hostname: ?string, key: string, port: int}
     */
    private function siteSshHost(Site $site, string $repoUrl, bool $usesToken): array
    {
        return [
            'host' => $this->sshHost($repoUrl, $site->getSshKeyName(), $usesToken),
            'hostname' => $this->sshHostname(self::providerSshHostname($site->sourceControl?->provider())),
            'key' => $site->getSshKeyName(),
            'port' => $site->sourceControl?->provider()->getSshPort() ?? 22,
        ];
    }

    private function sshHost(string $repoUrl, string $keyName, bool $usesToken): string
    {
        if ($usesToken) {
            return '';
        }

        $host = str($repoUrl)->after('@')->before(':')->replaceEnd('-'.$keyName, '')->toString();
        if (preg_match(self::PLAIN_HOST, $host) !== 1) {
            throw new RuntimeException('Invalid SSH repository host.');
        }

        return $host;
    }

    public static function providerSshHostname(?SourceControlProvider $provider): ?string
    {
        return $provider instanceof HasSshHostname ? $provider->getSshHostname() : null;
    }

    private function sshHostname(?string $hostname): ?string
    {
        if ($hostname !== null && preg_match(self::PLAIN_HOST, $hostname) !== 1) {
            throw new RuntimeException('Invalid SSH hostname.');
        }

        return $hostname;
    }
}
