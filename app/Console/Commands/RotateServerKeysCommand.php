<?php

namespace App\Console\Commands;

use App\Actions\Server\RotateServerKey;
use App\Enums\ServerKeyState;
use App\Enums\ServerStatus;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\Server;
use App\ServerProviders\Custom;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class RotateServerKeysCommand extends Command
{
    protected $signature = 'servers:rotate-keys
        {--finish : Remove the previous key from servers that already use their own}
        {--server= : Rotate the key of a held server after you checked it}';

    protected $description = 'Give every custom server its own SSH key';

    public function handle(RotateServerKey $rotate): int
    {
        $servers = Server::query()->with('project')->get();
        $custom = $servers->where('provider', Custom::id());

        if ($this->option('server')) {
            return $this->rotateOne($rotate, $servers->firstWhere('id', (int) $this->option('server')));
        }

        $this->table(['ID', 'Server', 'Address', 'Project', 'State'], $custom->map(fn (Server $server): array => [
            $server->id, $server->name, "{$server->ip}:{$server->port}", $server->project->name, $this->state($rotate, $server),
        ])->all());

        return $this->option('finish') ? $this->finish($rotate, $custom) : $this->rotateAll($rotate, $servers);
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function rotateAll(RotateServerKey $rotate, Collection $servers): int
    {
        foreach ($servers->filter($rotate->isReachable(...)) as $server) {
            $due = $rotate->isRotationDue($server);
            $pending = $rotate->isPending($server) && $rotate->heldReason($server) === null;

            if ($rotate->isRemovalDue($server)) {
                dispatch(new RotateServerKeyJob($server, finish: true))->onQueue('ssh');
            }

            if ($due) {
                $rotate->start($server, fn (array $state): array => ($state['requested'] ?? false)
                    ? []
                    : ['remove_previous_after' => $state['schedule']['remove_previous_after'] ?? null]);
            } elseif ($pending) {
                dispatch(new RotateServerKeyJob($server))->onQueue('ssh');
            }
        }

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
        $ready = $servers->filter(fn (Server $server): bool => $rotate->isReachable($server) && $rotate->hasPreviousKey($server));
        $shared = $servers->filter($rotate->usesSharedKey(...));

        if ($ready->isEmpty()) {
            $this->info('There are no previous keys to remove.');

            return self::SUCCESS;
        }

        $this->warn('Export Vito first. Older exports and backups cannot log in to these servers once the previous key is gone.');
        if ($shared->isNotEmpty()) {
            $this->warn('These servers do not have their own key yet. They lose access if they are the same machine as another server: '
                .$shared->map(fn (Server $server): string => "{$server->name} (#{$server->id})")->implode(', '));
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

        return match ($rotate->state($server)) {
            ServerKeyState::INSTALLING => 'Installing',
            ServerKeyState::KEY_MISSING => 'Key file missing',
            ServerKeyState::INSTALLATION_FAILED => 'Skipped, the installation failed',
            ServerKeyState::HELD => 'Held: '.$rotate->heldReason($server),
            ServerKeyState::OFFLINE => 'Offline',
            ServerKeyState::FAILED => "Failed, tries again: {$error}",
            ServerKeyState::WAITING => 'Waiting',
            ServerKeyState::PREVIOUS_KEY => $error ? "Previous key not removed: {$error}" : 'Has its own key, previous key not removed',
            ServerKeyState::NEVER_ROTATED, ServerKeyState::UP_TO_DATE => 'Done',
        };
    }
}
