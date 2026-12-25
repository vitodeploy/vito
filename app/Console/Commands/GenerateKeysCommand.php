<?php

namespace App\Console\Commands;

use App\Actions\Server\GenerateInstanceKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class GenerateKeysCommand extends Command
{
    protected $signature = 'ssh-key:generate
        {--force : Replace the existing keys}
        {--upgrade : Replace the existing keys once if they were created before version 4.4.0}';

    protected $description = 'Generate keys';

    public function handle(GenerateInstanceKey $instanceKey): void
    {
        if ($this->option('upgrade')) {
            $this->info($instanceKey->ensure() ? 'Keys generated successfully.' : 'Keys are up to date.');

            return;
        }

        if (File::exists(storage_path(config('core.ssh_private_key_name'))) && ! $this->option('force')) {
            $this->error('Keys already exist. Use --force to overwrite.');

            return;
        }

        $instanceKey->generate();

        $this->info('Keys generated successfully.');
    }
}
