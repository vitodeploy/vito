<?php

namespace App\SiteTypes;

use App\Actions\Site\PrepareLaravelRustSite;
use App\Actions\Worker\InstallWorker;
use App\Actions\Worker\RestartSiteWorkers;
use App\DTOs\DynamicField;
use App\Enums\WorkerStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\RuntimePresets\LaravelRust as Preset;
use App\Tooling\NodeTooling;
use App\Tooling\RustTooling;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class LaravelRust extends AbstractProxiedSiteType
{
    public static function id(): string
    {
        return 'laravel-rust';
    }

    public static function make(): self
    {
        return new self(new Site(['type' => self::id()]));
    }

    public function language(): string
    {
        return 'rust';
    }

    public static function createTimeTools(): array
    {
        return ['rust', 'node'];
    }

    public static function requiredTooling(): array
    {
        return ['rust', 'node'];
    }

    public static function toolingVersionConstraints(): array
    {
        return ['rust' => (new Preset)->versions(), 'node' => ['24', '22']];
    }

    public static function formFields(): array
    {
        return [
            DynamicField::make('rust_version')->select()->label('Rust Version')
                ->options((new Preset)->versions())->default('1.99'),
            DynamicField::make('node_version')->select()->label('Node.js Version')
                ->options(['24', '22'])->default('24'),
            ...parent::sharedFormFields(),
        ];
    }

    public function createRules(array $input): array
    {
        return [
            ...parent::createRules($input),
            'rust_version' => ['required', Rule::in((new Preset)->versions())],
            'node_version' => ['required', Rule::in(['24', '22'])],
        ];
    }

    public function data(array $input): array
    {
        return [
            'rust_version' => $input['rust_version'],
            'node_version' => $input['node_version'],
            'start_command' => ($input['start_command'] ?? '') ?: $this->defaultStartCommand(),
        ];
    }

    public function install(): void
    {
        parent::install();
        app(PrepareLaravelRustSite::class)->handle($this->site);
    }

    protected function repositoryPath(): string
    {
        return $this->site->basePath().'/source';
    }

    public function assertReadyToDeploy(): void
    {
        parent::assertReadyToDeploy();
        if (! $this->site->modernDeploymentEnabled()) {
            throw ValidationException::withMessages(['type' => 'Laravel Rust requires release directories. Complete site installation before deploying.']);
        }
        if (! in_array((new RustTooling)->installedVersion($this->site), (new Preset)->versions(), true)) {
            throw ValidationException::withMessages(['rust_version' => 'Laravel Rust requires Rust 1.99 or later. Install a supported toolchain before deploying.']);
        }
        if (! in_array((new NodeTooling)->installedVersion($this->site), static::toolingVersionConstraints()['node'], true)) {
            throw ValidationException::withMessages(['node_version' => 'Laravel Rust requires Node.js 22 or 24. Install a supported version before deploying.']);
        }
    }

    public function defaultDeploymentScript(): string
    {
        return "echo 'Laravel Rust uses the Build and Pre-flight release scripts. Classic deployment is not supported.'\nexit 1\n";
    }

    protected function defaultStartCommand(): string
    {
        return 'env ./.vito/bin/app';
    }

    public function deploymentEnvironment(): array
    {
        return [...parent::deploymentEnvironment(), 'SERVER_HOST' => '127.0.0.1', 'SERVER_PORT' => (string) $this->site->port];
    }

    protected function installBootstrapWorkerImmediately(): bool
    {
        return true;
    }

    protected function knownDefaultStartCommands(): array
    {
        return [$this->defaultStartCommand(), $this->startCommand()];
    }

    public function afterDeploy(Deployment $deployment): void
    {
        $worker = $this->bootstrapWorker();
        $verifyBootstrap = $worker === null || $worker->status === WorkerStatus::FAILED;
        if ($worker?->status === WorkerStatus::FAILED) {
            app(InstallWorker::class)->install($worker);
        }
        parent::afterDeploy($deployment);
        if ($verifyBootstrap) {
            $this->site->unsetRelation('workers');
            app(RestartSiteWorkers::class)->restart($this->site, $deployment->log);
        }
        $this->assertWorkersRunning();
    }

    public function afterReleaseRestore(Deployment $deployment): void
    {
        app(RestartSiteWorkers::class)->restart($this->site, $deployment->log);
        if ($this->bootstrapWorker() === null) {
            $this->afterDeploy($deployment);
        }
        $this->assertWorkersRunning();
    }

    private function assertWorkersRunning(): void
    {
        if ($this->site->workers()->where('status', '!=', WorkerStatus::RUNNING)->exists()) {
            throw new RuntimeException('Site processes failed to start. Check the worker logs.');
        }
    }
}
