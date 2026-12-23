<?php

namespace App\Console\Commands;

use App\Actions\Server\RotateServerKey;
use App\Enums\ServerStatus;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\Server;
use App\ServerProviders\Custom;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class RotateServerKeysCommand extends Command
{
    protected $signature = 'servers:rotate-keys
        {--finish : Remove the previous key from servers that already use their own}
        {--server= : Rotate the key of a held server after you checked it}';

    protected $description = 'Give every custom server its own SSH key';

    public function handle(RotateServerKey $rotate): int
    {
        $servers = Server::query()->with('project')->where('provider', Custom::id())->get();

        if ($this->option('server')) {
            return $this->rotateOne($rotate, $servers->firstWhere('id', (int) $this->option('server')));
        }

        $this->table(['ID', 'Server', 'Address', 'Project', 'State'], $servers->map(fn (Server $server): array => [
            $server->id, $server->name, "{$server->ip}:{$server->port}", $server->project->name, $this->state($rotate, $server),
        ])->all());

        return $this->option('finish') ? $this->finish($rotate, $servers) : $this->rotateAll($rotate, $servers);
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function rotateAll(RotateServerKey $rotate, Collection $servers): int
    {
        $servers
            ->filter(fn (Server $server): bool => $this->isReachable($server)
                && $rotate->isPending($server)
                && $rotate->heldReason($server) === null)
            ->each(fn (Server $server) => dispatch(new RotateServerKeyJob($server))->onQueue('ssh'));

        return self::SUCCESS;
    }

    private function rotateOne(RotateServerKey $rotate, ?Server $server): int
    {
        if (! $server || ! $rotate->isPending($server) || $server->status === ServerStatus::INSTALLING) {
            $this->error('This server has no key to rotate.');

            return self::FAILURE;
        }

        dispatch(new RotateServerKeyJob($server, force: true))->onQueue('ssh');
        $this->info('The key is being rotated. Run the command again to see the result.');

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function finish(RotateServerKey $rotate, Collection $servers): int
    {
        $ready = $servers->filter(fn (Server $server): bool => $this->isReachable($server) && $rotate->hasPreviousKey($server));
        $pending = $servers->filter(fn (Server $server): bool => $rotate->isPending($server));

        if ($ready->isEmpty()) {
            $this->info('There are no previous keys to remove.');

            return self::SUCCESS;
        }

        $this->warn('Export Vito first. Older exports and backups cannot log in to these servers once the previous key is gone.');
        if ($pending->isNotEmpty()) {
            $this->warn('These servers do not have their own key yet. They lose access if they are the same machine as another server: '
                .$pending->map(fn (Server $server): string => "{$server->name} (#{$server->id})")->implode(', '));
        }

        if (! $this->confirm("Remove the previous key from {$ready->count()} server(s)?")) {
            return self::FAILURE;
        }

        $ready->each(fn (Server $server) => dispatch(new RotateServerKeyJob($server, finish: true))->onQueue('ssh'));
        $this->info('The previous keys are being removed. Run the command again to see the result.');

        return self::SUCCESS;
    }

    private function state(RotateServerKey $rotate, Server $server): string
    {
        $error = $rotate->lastError($server);

        return match (true) {
            $server->status === ServerStatus::INSTALLING => 'Installing',
            ! File::exists($server->sshKey()['private_key_path']) => 'Key file missing',
            $rotate->hasPreviousKey($server) => $error ? "Previous key not removed: {$error}" : 'Has its own key, previous key not removed',
            ! $rotate->isPending($server) => 'Done',
            $server->status === ServerStatus::INSTALLATION_FAILED => 'Skipped, the installation failed',
            $rotate->heldReason($server) !== null => 'Held: '.$rotate->heldReason($server),
            ! $this->isReachable($server) => 'Offline',
            $error !== null => "Failed, tries again: {$error}",
            default => 'Waiting',
        };
    }

    private function isReachable(Server $server): bool
    {
        return in_array($server->status, [ServerStatus::READY, ServerStatus::UPDATING], true);
    }
}
