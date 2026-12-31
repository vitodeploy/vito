<?php

namespace App\Tooling;

class PnpmTooling extends AbstractMiseTooling
{
    public static function id(): string
    {
        return 'pnpm';
    }

    public static function label(): string
    {
        return 'pnpm';
    }

    public static function description(): string
    {
        return 'Fast, disk space efficient package manager for Node.js projects.';
    }

    public static function supportedVersions(): array
    {
        return ['12', '11', '10', '9', '8'];
    }

    public static function commands(): array
    {
        return ['pnpm', 'pnpx'];
    }

    protected function minimumMiseVersion(string $version): ?string
    {
        return version_compare($version, '11', '>=') ? '2026.4.27' : null;
    }
}
