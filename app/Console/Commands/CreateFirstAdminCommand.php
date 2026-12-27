<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\StreamableInputInterface;

class CreateFirstAdminCommand extends Command
{
    protected $signature = 'user:create-first {name} {email}';

    protected $description = 'Create the admin of a new Docker instance, with the password from standard input or a random one';

    protected $hidden = true;

    public function handle(): int
    {
        if (User::query()->exists()) {
            return self::SUCCESS;
        }

        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
        $password = rtrim((string) stream_get_contents($stream ?? STDIN), "\r\n");
        $isRandom = in_array(trim($password), ['', 'password'], true);

        if ($isRandom) {
            $password = Str::password(20, symbols: false);
        }

        $result = $this->call('user:create', [
            'name' => $this->argument('name'),
            'email' => $this->argument('email'),
            'password' => $password,
        ]);

        if ($isRandom && $result === self::SUCCESS) {
            $this->output->writeln([
                '',
                '============================================================',
                ' PASSWORD is not set or is "password".',
                ' Vito created a random password for the first admin:',
                '',
                '   Email:    '.$this->argument('email'),
                '   Password: '.$password,
                '',
                ' It is shown only once. Change it after you log in.',
                '============================================================',
                '',
            ]);
        }

        return $result;
    }
}
