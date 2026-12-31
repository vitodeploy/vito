<?php

namespace App\Actions\Server;

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

class CheckBackup
{
    private const REQUIRED_FILES = ['database.sqlite', 'ssh-public.key', 'ssh-private.pem'];

    /**
     * Refuses an unpacked backup that would replace only a part of the instance.
     *
     * @throws ValidationException
     */
    public function check(string $directory): void
    {
        foreach (self::REQUIRED_FILES as $file) {
            if (! File::isFile($directory.'/'.$file)) {
                throw ValidationException::withMessages(['backup_file' => "The backup has no {$file}. Upload a file made with Export, without unpacking it."]);
            }
        }
    }
}
