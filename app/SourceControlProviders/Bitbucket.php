<?php

namespace App\SourceControlProviders;

use App\Exceptions\FailedToDeployGitHook;
use App\Exceptions\FailedToDeployGitKey;
use App\Exceptions\FailedToDestroyGitHook;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class Bitbucket extends AbstractSourceControlProvider implements HasSshHostname, SupportsApplications
{
    protected string $apiUrl = 'https://api.bitbucket.org/2.0';

    public static function id(): string
    {
        return 'bitbucket';
    }

    public function createRules(array $input): array
    {
        return [
            'username' => 'required',
            'password' => 'required',
        ];
    }

    public function createData(array $input): array
    {
        return [
            'username' => $input['username'] ?? '',
            'password' => $input['password'] ?? '',
        ];
    }

    public function data(): array
    {
        return [
            'username' => $this->sourceControl->provider_data['username'] ?? '',
            'password' => $this->sourceControl->provider_data['password'] ?? '',
        ];
    }

    public function connect(): bool
    {
        try {
            $res = Http::withHeaders($this->getAuthenticationHeaders())
                ->get($this->apiUrl.'/repositories');
        } catch (Exception) {
            return false;
        }

        return $res->successful();
    }

    /**
     * @throws Exception
     */
    public function getRepo(string $repo): mixed
    {
        $res = Http::withHeaders($this->getAuthenticationHeaders())
            ->get($this->apiUrl."/repositories/$repo");

        $this->handleResponseErrors($res, $repo);

        return $res->json();
    }

    public function getDefaultBranch(string $repo): ?string
    {
        $branch = $this->getRepo($repo)['mainbranch']['name'] ?? null;

        return is_string($branch) ? $branch : null;
    }

    public function getFileContents(string $repo, string $branch, string $path): ?string
    {
        $res = Http::withHeaders($this->getAuthenticationHeaders())
            ->get($this->apiUrl."/repositories/$repo/src/".rawurlencode($branch).'/'.$path);

        return $this->repositoryFile($res, $repo);
    }

    public function fullRepoUrl(string $repo, string $key): string
    {
        return sprintf('git@bitbucket.org-%s:%s.git', $key, $repo);
    }

    public function getSshHostname(): string
    {
        return 'ssh.bitbucket.org';
    }

    /**
     * @throws FailedToDeployGitHook
     */
    public function deployHook(string $repo, array $events, string $secret): array
    {
        try {
            $response = Http::withHeaders($this->getAuthenticationHeaders())
                ->post($this->apiUrl."/repositories/$repo/hooks", [
                    'description' => 'deploy',
                    'url' => url('/api/git-hooks?secret='.$secret),
                    'events' => [
                        'repo:'.implode(',', $events),
                    ],
                    'active' => true,
                ]);
        } catch (Exception $e) {
            throw new FailedToDeployGitHook($e->getMessage());
        }

        if ($response->status() != 201) {
            throw new FailedToDeployGitHook($response->body());
        }

        return [
            'hook_id' => json_decode($response->body())->uuid,
            'hook_response' => json_decode($response->body()),
        ];
    }

    /**
     * @throws FailedToDestroyGitHook
     */
    public function destroyHook(string $repo, string $hookId): void
    {
        $hookId = urlencode($hookId);
        try {
            $response = Http::withHeaders($this->getAuthenticationHeaders())
                ->delete($this->apiUrl."/repositories/$repo/hooks/$hookId");
        } catch (Exception $e) {
            throw new FailedToDestroyGitHook($e->getMessage());
        }

        if (! in_array($response->status(), [204, 404], true)) {
            throw new FailedToDestroyGitHook($response->body());
        }
    }

    /**
     * @throws Exception
     */
    public function getLastCommit(string $repo, string $branch): ?array
    {
        $res = Http::withHeaders($this->getAuthenticationHeaders())
            ->get($this->apiUrl."/repositories/$repo/commits", ['include' => $branch]);

        $this->handleResponseErrors($res, $repo);

        $commits = $res->json();

        if (isset($commits['values']) && count($commits['values']) > 0) {
            return [
                'commit_id' => $commits['values'][0]['hash'],
                'commit_data' => [
                    'name' => $this->getCommitter($commits['values'][0]['author']['raw'])['name'] ?? null,
                    'email' => $this->getCommitter($commits['values'][0]['author']['raw'])['email'] ?? null,
                    'message' => str_replace("\n", '', $commits['values'][0]['message']),
                    'url' => $commits['values'][0]['links']['html']['href'] ?? null,
                ],
            ];
        }

        return null;
    }

    /**
     * @throws FailedToDeployGitKey
     */
    public function deployReadOnlyKey(string $title, string $repo, string $key): string
    {
        return $this->deployKey($title, $repo, $key);
    }

    public function deployKey(string $title, string $repo, string $key): string
    {
        return $this->registerDeployKey(
            fn () => Http::withHeaders($this->getAuthenticationHeaders()),
            $this->apiUrl."/repositories/$repo/deploy-keys",
            ['label' => $title, 'key' => $key], pageSizeParameter: 'pagelen', collectionKey: 'values',
        );
    }

    public function findDeployKey(string $repo, string $key): ?string
    {
        return $this->lookupDeployKey(fn () => Http::withHeaders($this->getAuthenticationHeaders()), $this->apiUrl."/repositories/$repo/deploy-keys", $key, pageSizeParameter: 'pagelen', collectionKey: 'values');
    }

    public function deleteDeployKey(string $keyId, string $repo): void
    {
        try {
            $response = Http::withHeaders($this->getAuthenticationHeaders())
                ->delete($this->apiUrl."/repositories/$repo/deploy-keys/$keyId");

            if (! $response->successful() && $response->status() !== 404) {
                throw new \RuntimeException('Deploy key removal was rejected by the source control.');
            }
        } catch (Throwable) {
            throw new \RuntimeException('Unable to remove the source-control deploy key.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getCommitter(string $raw): array
    {
        $committer = explode(' <', $raw);

        return [
            'name' => $committer[0],
            'email' => Str::replace('>', '', $committer[1]),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function getAuthenticationHeaders(): array
    {
        $username = $this->data()['username'];
        $password = $this->data()['password'];
        $basicAuth = base64_encode("$username:$password");

        return [
            'Authorization' => 'Basic '.$basicAuth,
        ];
    }

    public function getPushBranches(array $payload): array
    {
        return collect(data_get($payload, 'push.changes', []))
            ->filter(fn (array $change): bool => data_get($change, 'new.type') === 'branch' && ! ($change['closed'] ?? false))
            ->pluck('new.name')->filter(fn ($name): bool => is_string($name) && $name !== '')->unique()->values()->all();
    }

    public function getWebhookBranch(array $payload): string
    {
        return data_get($payload, 'push.changes.0.new.name', 'default-branch');
    }
}
