<?php

namespace App\RuntimePresets;

use App\Support\RepositoryFiles;
use App\Traits\ServesLaravelBinary;

class LaravelGo extends Go
{
    use ServesLaravelBinary;

    public static function id(): string
    {
        return 'laravel-go';
    }

    public static function label(): string
    {
        return 'Laravel Go';
    }

    public function detect(RepositoryFiles $files): ?array
    {
        return preg_match('/^(?:require\h+|\h+)go\.laravel\.com\h+v\S+\h*(?:\/\/.*)?\r?$/m', $files->get('go.mod') ?? '')
            ? parent::detect($files)
            : null;
    }

    protected function minimumVersion(): string
    {
        return '1.27';
    }

    protected function databaseDriverWarning(): string
    {
        return 'The Laravel Go starter registers only the PostgreSQL driver. Add mysql.Driver to Drivers in bootstrap/app.go to use the attached database.';
    }
}
