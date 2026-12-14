<?php

namespace App\RuntimePresets;

use App\Models\Environment;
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
        if ($environment->variables()->where('key', 'APP_URL')->exists()) {
            return [];
        }

        return ['Set APP_URL to this environment\'s URL. Outside local and testing, Laravel Rust answers only requests for that host.'];
    }

    public function detect(RepositoryFiles $files): ?array
    {
        return preg_match('/^\h*(?:laravel-rust\h*=|\[\h*dependencies\.laravel-rust\h*\])/m', $files->get('Cargo.toml') ?? '') === 1 ? parent::detect($files) : null;
    }
}
