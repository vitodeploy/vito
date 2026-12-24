<?php

namespace App\SiteTypes;

use App\DTOs\DynamicField;
use App\Exceptions\FailedToDeployGitKey;
use App\Exceptions\SSHError;
use App\Models\Site;
use App\RuntimePresets\LaravelRust as LaravelRustPreset;
use App\Tooling\NodeTooling;
use App\Tooling\RustTooling;
use Closure;
use Illuminate\Validation\Rule;

class LaravelRust extends AbstractProxiedSiteType
{
    public static function id(): string
    {
        return 'laravel-rust';
    }

    public function language(): string
    {
        return 'rust';
    }

    public static function make(): self
    {
        return new self(new Site(['type' => self::id()]));
    }

    public static function createTimeTools(): array
    {
        return ['rust', 'node'];
    }

    public static function requiredTooling(): array
    {
        return ['rust', 'node'];
    }

    /**
     * @return array<int, DynamicField>
     */
    public static function formFields(): array
    {
        return array_merge(
            [
                DynamicField::make('rust_version')
                    ->toolingPicker(RustTooling::class)
                    ->componentProps(['versions' => (new LaravelRustPreset)->versions()])
                    ->description('Laravel Rust needs Rust 1.99 or later.'),
                DynamicField::make('node_version')
                    ->toolingPicker(NodeTooling::class)
                    ->description('Builds the frontend assets.'),
            ],
            parent::sharedFormFields(),
        );
    }

    public function createRules(array $input): array
    {
        return array_merge(parent::createRules($input), [
            'rust_version' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! in_array($value, (new LaravelRustPreset)->versions(), true)) {
                    $fail("Laravel Rust needs Rust 1.99 or later. If this user already has an older version, change it under Tooling on one of the user's sites, or choose another user.");
                }
            }],
            'node_version' => ['required', Rule::in(NodeTooling::supportedVersions())],
        ]);
    }

    public function data(array $input): array
    {
        return [
            'rust_version' => $input['rust_version'] ?? (new LaravelRustPreset)->versions()[0],
            'node_version' => $input['node_version'] ?? NodeTooling::supportedVersions()[0],
            'start_command' => ! empty($input['start_command']) ? $input['start_command'] : $this->defaultStartCommand(),
        ];
    }

    /**
     * @throws FailedToDeployGitKey
     * @throws SSHError
     */
    public function install(): void
    {
        parent::install();
        $this->ensureEnvFile();
    }

    protected function deployCommands(): array
    {
        $scripts = (new LaravelRustPreset)->defaultScripts();

        return [
            trim($scripts['build']),
            <<<'BASH'
            grep -Eq "^[[:space:]]*(export[[:space:]]+)?APP_KEY[[:space:]]*=[[:space:]]*(\"[^\"]|'[^']|[^\"'#[:space:]])" .env || ./target/release/app key:generate
            BASH,
            trim($scripts['pre-release']),
        ];
    }

    protected function defaultStartCommand(): string
    {
        return 'env SERVER_HOST=127.0.0.1 SERVER_PORT='.$this->site->port.' ./target/release/app';
    }
}
