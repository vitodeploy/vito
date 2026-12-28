<?php

namespace App\Jobs\Server\Security;

use App\DTOs\SocketEventDTO;
use App\Enums\SecurityControlStatus;
use App\Events\SocketEvent;
use App\Exceptions\SSHError;
use App\Http\Resources\ServerResource;
use App\Jobs\Server\CheckForUpdatesJob;
use App\Models\Server;
use App\Models\ServerLog;
use App\SSH\OS\AptRepositories;
use App\Traits\UniqueQueue;
use Closure;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;

class ManageAptRepositoriesJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    private const CRITICAL_ATTEMPTS = 10;

    private const OUTCOMES = [
        'rolled_back' => 'The source update failed, so the previous source was restored: ',
        'restore_failed' => 'The source update failed and the previous source could not be restored: ',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(protected Server $server, protected string $operation, protected array $payload = []) {}

    protected function lockSeconds(): int
    {
        return (int) config('horizon.defaults.ssh.timeout', 3630);
    }

    public function handle(): void
    {
        $this->run("server-{$this->server->id}", function (): void {
            $runLock = $this->server->updateRunLock();
            if (! $runLock->get()) {
                throw new LockTimeoutException;
            }

            try {
                $this->apply();
            } finally {
                $runLock->release();
            }
        });
    }

    private function apply(): void
    {
        $repositories = $this->server->aptRepositories();

        $result = match ($this->operation) {
            'toggle' => $repositories->toggle($this->payload['repository'], $this->payload['hash'], $this->payload['enabled']),
            'add' => $repositories->add($this->payload['name'], $this->payload['content'], $this->payload['key_url']),
            'addPpa' => $repositories->addPpa($this->payload['ppa']),
            'remove' => $repositories->remove($this->payload['repository'], $this->payload['hash']),
            'refreshKey' => $repositories->refreshKey($this->payload['source']),
            'checkMigration' => $repositories->checkMigration($this->payload['repository'], $this->payload['hash'], $this->payload['target']),
            'migrate' => $repositories->migrate($this->payload['repository'], $this->payload['hash'], $this->payload['target'], $this->payload['target_hash'], $this->payload['packages'] ?? []),
            default => throw new InvalidArgumentException("Unknown repository operation [{$this->operation}]."),
        };

        try {
            $this->store(function (array $stored) use ($result): array {
                $values = $this->values($stored, $result);

                return [...$values, 'keep_error' => ($values['error'] ?? null) !== null, 'revision' => (int) ($stored['revision'] ?? 0) + 1];
            });
        } catch (RuntimeException $e) {
            if ($this->operation === 'migrate' && $result['restore_failed']) {
                $this->storeRestoreFailure(fn (array $stored): array => [...$this->values($stored, $result), 'revision' => (int) ($stored['revision'] ?? 0) + 1]);
            }
            throw $e;
        }

        $this->broadcast();

        CheckForUpdatesJob::dispatch($this->server)->onQueue('ssh');
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function values(array $stored, array $result): array
    {
        if ($this->operation === 'checkMigration') {
            $repository = $this->payload['repository'];

            return [
                ...Arr::except($stored, 'migration'),
                'status' => SecurityControlStatus::READY->value,
                'error' => $result['stale'] ? AptRepositories::STALE_MESSAGE : null,
                ...$result['stale'] ? [] : ['migration' => [
                    'file' => $repository['file'],
                    'line' => $repository['line'],
                    'uri' => $repository['uris'][0],
                    'hash' => $this->payload['hash'],
                    'from' => $repository['uris'][0],
                    'to' => $this->payload['target']['uri'],
                    'label' => $this->payload['target']['label'],
                    'target' => $this->payload['target'],
                    'target_hash' => $this->payload['target_hash'] ?? null,
                    ...Arr::except($result, 'stale'),
                    'checked_at' => now()->toIso8601String(),
                ]],
            ];
        }

        $values = [
            ...AptRepositories::apply($stored, $result),
            'status' => SecurityControlStatus::READY->value,
            'error' => AptRepositories::notice($result),
        ];

        if ($this->operation !== 'migrate') {
            return $values;
        }

        unset($values['migration']);
        $outcome = $result['restore_failed'] ? 'restore_failed' : ($result['rolled_back'] ? 'rolled_back' : null);
        if ($outcome === null) {
            return $values;
        }

        $error = self::OUTCOMES[$outcome].($result['message'] ?? 'see the server logs for details.');

        return $this->outcome($stored, [
            ...$values,
            'status' => $outcome === 'restore_failed' ? SecurityControlStatus::FAILED->value : SecurityControlStatus::READY->value,
            'error' => $error,
        ], $outcome, $error);
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function outcome(array $stored, array $values, string $outcome, string $message): array
    {
        $migration = $stored['migration'] ?? null;
        if (! is_array($migration)) {
            $repository = $this->payload['repository'] ?? null;
            if (! is_array($repository)) {
                return $values;
            }
            $migration = [
                'file' => $repository['file'],
                'line' => $repository['line'],
                'uri' => $repository['uris'][0],
                'hash' => $this->payload['hash'] ?? null,
                'from' => $repository['uris'][0],
                'to' => $this->payload['target']['uri'] ?? null,
                'label' => $this->payload['target']['label'] ?? null,
                'packages' => [],
                'simulation' => ['ok' => true, 'errors' => []],
                'target_errors' => [],
                'nolist' => false,
                'warnings' => [],
                'checked_at' => now()->toIso8601String(),
            ];
        }

        return [
            ...$values,
            'migration' => [...$migration, 'result' => 'blocked', 'outcome' => $outcome, 'message' => $message],
        ];
    }

    public function failed(Exception $e): void
    {
        $message = $this->message($e);
        $content = $e instanceof SSHError ? (string) $e->getLog()?->getContent() : '';
        $outcome = match (true) {
            $this->operation !== 'migrate', $e instanceof RuntimeException && $e->getPrevious() instanceof LockTimeoutException => null,
            preg_match('/^VITO_APT_RESTORE_FAILED$/m', $content) === 1 => 'restore_failed',
            preg_match('/^VITO_APT_ROLLED_BACK$/m', $content) === 1 => 'rolled_back',
            default => 'failed',
        };
        $message = isset(self::OUTCOMES[$outcome]) ? self::OUTCOMES[$outcome].$message : $message;

        $values = function (array $stored) use ($message, $outcome): array {
            $values = [...$stored, 'status' => SecurityControlStatus::FAILED->value, 'error' => $message];

            return $outcome !== null ? $this->outcome($stored, $values, $outcome, $message) : $values;
        };

        if ($outcome === 'restore_failed') {
            $this->storeRestoreFailure($values);
        } elseif ($outcome !== null || ($this->server->refresh()->feature_data['apt_repositories']['migration']['outcome'] ?? null) !== 'restore_failed') {
            $this->store($values, false, self::CRITICAL_ATTEMPTS);
        }

        ServerLog::log($this->server, "apt-repositories-{$this->operation}-failed", $e->getMessage());

        $this->broadcast();
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $values
     *
     * @throws RuntimeException
     */
    private function store(Closure $values, bool $throw = true, int $attempts = 3): void
    {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $this->server->withPackageUpdatesLock(function () use ($values): void {
                    $this->server->jsonUpdate('feature_data', 'apt_repositories', AptRepositories::holdRestore($values($this->server->feature_data['apt_repositories'] ?? [])));
                });

                return;
            } catch (LockTimeoutException $e) {
                if ($attempt < $attempts) {
                    continue;
                }
                if ($throw) {
                    throw new RuntimeException('Could not save the repository list. Run a check to refresh it.', previous: $e);
                }
                report($e);
            }
        }
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $values
     */
    private function storeRestoreFailure(Closure $values): void
    {
        try {
            $this->store($values, true, self::CRITICAL_ATTEMPTS);
        } catch (RuntimeException $e) {
            report($e);
            $this->server->jsonUpdate('feature_data', 'apt_repositories', AptRepositories::holdRestore($values($this->server->refresh()->feature_data['apt_repositories'] ?? [])));
        }
    }

    private function message(Exception $e): string
    {
        if ($e instanceof RuntimeException && $e->getPrevious() instanceof LockTimeoutException) {
            return $e->getMessage();
        }

        $content = $e instanceof SSHError ? (string) $e->getLog()?->getContent() : '';

        if (preg_match_all('/^VITO_APT_MSG\|(.+)$/m', $content, $matches) > 0) {
            return trim((string) end($matches[1]));
        }

        return 'Repository operation failed. See the server logs for details.';
    }

    private function broadcast(): void
    {
        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $this->server->project_id,
            type: 'security.updated',
            data: ['server_id' => $this->server->id],
        ));

        SocketEvent::dispatch(new SocketEventDTO(
            projectId: $this->server->project_id,
            type: 'server.updated',
            data: new ServerResource($this->server->refresh()),
        ));
    }
}
