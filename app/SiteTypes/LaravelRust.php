<?php

namespace App\SiteTypes;

use App\DTOs\DynamicField;
use App\Exceptions\FailedToDeployGitKey;
use App\Exceptions\SSHError;
use App\Models\Site;
use App\Tooling\NodeTooling;
use App\Tooling\RustTooling;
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
                    ->toolingPicker(RustTooling::class),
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
            'rust_version' => ['required', Rule::in(RustTooling::supportedVersions())],
            'node_version' => ['required', Rule::in(NodeTooling::supportedVersions())],
        ]);
    }

    public function data(array $input): array
    {
        return [
            'rust_version' => $input['rust_version'] ?? RustTooling::supportedVersions()[0],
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
        return [
            'cargo build --release --locked',
            'npm ci',
            'npm run build',
            "grep -q '^APP_KEY=.' .env || ./target/release/app key:generate",
            './target/release/app migrate --force',
        ];
    }

    protected function defaultStartCommand(): string
    {
        return 'env SERVER_HOST=127.0.0.1 SERVER_PORT='.$this->site->port.' ./target/release/app';
    }
}
