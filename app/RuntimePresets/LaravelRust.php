<?php

namespace App\RuntimePresets;

use App\Models\Environment;
use App\Models\EnvironmentAttachment;
use App\Support\RepositoryFiles;
use App\Tooling\NodeTooling;
use App\Traits\HasLaravelAppKey;

class LaravelRust extends Rust
{
    use HasLaravelAppKey;

    public static function id(): string
    {
        return 'laravel-rust';
    }

    public static function label(): string
    {
        return 'Laravel Rust';
    }

    public function versions(): array
    {
        return array_values(array_filter(parent::versions(), fn (string $version): bool => version_compare($version, '1.99', '>=')));
    }

    public function additionalTooling(): array
    {
        return [NodeTooling::id() => NodeTooling::supportedVersions()[0]];
    }

    public function startCommand(): ?string
    {
        return 'SERVER_HOST=127.0.0.1 SERVER_PORT=$PORT '.parent::startCommand();
    }

    public function schedulerCommand(): ?string
    {
        return parent::startCommand().' schedule:run';
    }

    public function sharedPaths(): array
    {
        return ['storage'];
    }

    public function suggestsDatabase(): bool
    {
        return true;
    }

    public function warnings(Environment $environment): array
    {
        $warnings = [];
        $url = trim($environment->variables()->firstWhere('key', 'APP_URL')->value ?? '');
        if (in_array(parse_url($url, PHP_URL_HOST), [null, false, 'localhost', '127.0.0.1'], true)) {
            $warnings[] = 'Set APP_URL to this environment\'s URL. Outside local and testing, Laravel Rust answers only requests for that host.';
        }
        if ($environment->attachments->contains(fn (EnvironmentAttachment $attachment): bool => $attachment->kind() === 'database' && $attachment->service()?->name !== 'postgresql')) {
            $warnings[] = 'Laravel Rust supports only PostgreSQL by default. Enable the database-mysql feature of laravel-rust in Cargo.toml to use the attached database.';
        }

        return $warnings;
    }

    public function attachmentAliases(EnvironmentAttachment $attachment, array $generic): array
    {
        $key = ($attachment->alias !== null ? $attachment->alias.'_' : '').'DATABASE_URL';

        return $attachment->service()?->name === 'mariadb' ? [$key => (string) preg_replace('/^mysql:/', 'mariadb:', $generic[$key])] : [];
    }

    protected function appKeyLengths(): array
    {
        return [32];
    }

    public function detect(RepositoryFiles $files): ?array
    {
        return $files->tomlHasKey('Cargo.toml', 'dependencies', 'laravel-rust') || $files->tomlHasKey('Cargo.toml', 'workspace.dependencies', 'laravel-rust')
            ? parent::detect($files)
            : null;
    }
}
