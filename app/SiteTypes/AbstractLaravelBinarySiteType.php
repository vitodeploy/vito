<?php

namespace App\SiteTypes;

use App\DTOs\DynamicField;
use App\Exceptions\FailedToDeployGitKey;
use App\Exceptions\SSHError;
use App\RuntimePresets\AbstractRuntimePreset;
use App\Tooling\AbstractTooling;
use App\Tooling\NodeTooling;
use Closure;
use Illuminate\Validation\Rule;

abstract class AbstractLaravelBinarySiteType extends AbstractProxiedSiteType
{
    abstract protected static function preset(): AbstractRuntimePreset;

    /**
     * @return class-string<AbstractTooling>
     */
    abstract protected static function languageTooling(): string;

    abstract protected function binary(): string;

    public function language(): string
    {
        return static::languageTooling()::id();
    }

    public static function createTimeTools(): array
    {
        return [static::languageTooling()::id(), NodeTooling::id()];
    }

    public static function requiredTooling(): array
    {
        return static::createTimeTools();
    }

    /**
     * @return array<int, DynamicField>
     */
    public static function formFields(): array
    {
        return array_merge(
            [
                DynamicField::make(static::languageTooling()::typeDataKey())
                    ->toolingPicker(static::languageTooling())
                    ->componentProps(['versions' => static::preset()->versions()])
                    ->description(static::versionRequirement()),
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
            static::languageTooling()::typeDataKey() => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! in_array($value, static::preset()->versions(), true)) {
                    $fail(static::versionRequirement()." If this user already has an older version, change it under Tooling on one of the user's sites, or choose another user.");
                }
            }],
            'node_version' => ['required', Rule::in(NodeTooling::supportedVersions())],
        ]);
    }

    public function data(array $input): array
    {
        $key = static::languageTooling()::typeDataKey();

        return [
            $key => $input[$key] ?? static::preset()->versions()[0],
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
        $scripts = static::preset()->defaultScripts();

        return [
            trim($scripts['build']),
            <<<'BASH'
            grep -Eq "^[[:space:]]*(export[[:space:]]+)?APP_KEY[[:space:]]*=[[:space:]]*(\"[^\"]|'[^']|[^\"'#[:space:]])" .env ||
            BASH.' '.$this->binary().' key:generate',
            trim($scripts['pre-release']),
        ];
    }

    protected function defaultStartCommand(): string
    {
        return 'env SERVER_HOST=127.0.0.1 SERVER_PORT='.$this->site->port.' '.$this->binary();
    }

    protected static function versionRequirement(): string
    {
        $versions = static::preset()->versions();

        return static::preset()::label().' needs '.static::languageTooling()::label().' '.end($versions).' or later.';
    }
}
