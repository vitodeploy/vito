<?php

namespace App\RuntimePresets;

use App\Support\RepositoryFiles;
use App\Traits\ServesLaravelBinary;

class LaravelRust extends Rust
{
    use ServesLaravelBinary;

    public static function id(): string
    {
        return 'laravel-rust';
    }

    public static function label(): string
    {
        return 'Laravel Rust';
    }

    public function detect(RepositoryFiles $files): ?array
    {
        return $files->tomlHasKey('Cargo.toml', 'dependencies', 'laravel-rust') || $files->tomlHasKey('Cargo.toml', 'workspace.dependencies', 'laravel-rust')
            ? parent::detect($files)
            : null;
    }

    protected function minimumVersion(): string
    {
        return '1.99';
    }

    protected function databaseDriverWarning(): string
    {
        return 'Laravel Rust supports only PostgreSQL by default. Enable the database-mysql feature of laravel-rust in Cargo.toml to use the attached database.';
    }
}
