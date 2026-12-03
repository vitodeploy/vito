<?php

namespace App\RuntimePresets;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Models\Environment;
use App\Models\EnvironmentAttachment;
use App\Support\RepositoryFiles;
use App\Tooling\NodeTooling;
use Closure;

class LaravelRust extends Rust
{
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
        return [NodeTooling::id() => '24'];
    }

    public function startCommand(): ?string
    {
        return 'env SERVER_HOST=127.0.0.1 SERVER_PORT="$PORT" ./.vito/bin/app';
    }

    public function schedulerCommand(): ?string
    {
        return './.vito/bin/app schedule:run';
    }

    public function sharedPaths(): array
    {
        return ['storage'];
    }

    public function suggestsDatabase(): bool
    {
        return true;
    }

    public function creationForm(): DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('app_key')->passwordWithToggle()->label('APP_KEY')
                ->description('Leave empty to generate a key. Import the existing key when moving an application.'),
        ]);
    }

    public function creationRules(): array
    {
        return ['app_key' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            $key = is_string($value) && str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : $value;
            if (! is_string($key) || strlen($key) !== 32 || (is_string($value) && preg_match('/[^\x21-\x7e]/', $value))) {
                $fail('Enter a 32-byte Laravel Rust key, such as the output of the application binary with key:generate --show.');
            }
        }]];
    }

    public function defaultVariables(Environment $environment, array $input): array
    {
        return [
            'APP_KEY' => ['value' => ($input['app_key'] ?? null) ?: 'base64:'.base64_encode(random_bytes(32)), 'is_secret' => true],
            'APP_ENV' => ['value' => 'production', 'is_secret' => false],
            'APP_DEBUG' => ['value' => 'false', 'is_secret' => false],
        ];
    }

    public function attachmentAliases(EnvironmentAttachment $attachment, array $generic): array
    {
        $prefix = $attachment->alias !== null ? $attachment->alias.'_' : '';
        if ($attachment->kind() === 'redis') {
            $namespace = 'vito_env_'.$attachment->environment_id;

            return [$prefix.'CACHE_PREFIX' => $namespace.':', $prefix.'REDIS_QUEUE' => $namespace];
        }

        return [$prefix.'DB_CONNECTION' => $attachment->service()?->name === 'postgresql' ? 'postgres' : 'mysql'];
    }

    public function detect(RepositoryFiles $files): ?array
    {
        if ($files->has('composer.json') || $files->tomlString('Cargo.toml', 'package', 'name') === null
            || $files->tomlDependencyVersion('Cargo.toml', 'laravel-rust') === null) {
            return null;
        }

        return parent::detect($files);
    }
}
