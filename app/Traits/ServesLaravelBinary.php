<?php

namespace App\Traits;

use App\Models\Environment;
use App\Models\EnvironmentAttachment;
use App\Tooling\NodeTooling;

/**
 * For presets of Laravel frameworks that compile to one binary. The preset it extends supplies the binary as its start command.
 */
trait ServesLaravelBinary
{
    use HasLaravelAppKey;

    abstract protected function minimumVersion(): string;

    abstract protected function databaseDriverWarning(): string;

    public function versions(): array
    {
        return array_values(array_filter(parent::versions(), fn (string $version): bool => version_compare($version, $this->minimumVersion(), '>=')));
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
            $warnings[] = 'Set APP_URL to this environment\'s URL. Outside local and testing, '.static::label().' answers only requests for that host.';
        }
        if ($environment->attachments->contains(fn (EnvironmentAttachment $attachment): bool => $attachment->kind() === 'database' && $attachment->service()?->name !== 'postgresql')) {
            $warnings[] = $this->databaseDriverWarning();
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
}
