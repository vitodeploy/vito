<?php

namespace App\SiteFeatures\ModernDeployment;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Exceptions\SSHError;
use App\Helpers\SSH;
use App\SiteFeatures\Action;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

class Enable extends Action
{
    protected SSH $ssh;

    public function name(): string
    {
        return 'Enable';
    }

    public function active(): bool
    {
        return ! $this->site->modernDeploymentEnabled();
    }

    public function form(): DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('alert')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('While the feature is in beta, it is recommended to enable it on new websites than a live production site!'),
            DynamicField::make('alert-2')
                ->alert()
                ->options(['type' => 'warning'])
                ->link('Documentation', 'https://vitodeploy.com/docs/sites/modern-deployment')
                ->description("Read the documentation first to see how Modern Deployment works. Enabling Modern Deployment will change your site's path."),
            DynamicField::make('alert-3')
                ->alert()
                ->options(['type' => 'warning'])
                ->description("If you have any workers, you need to delete it before enabling the modern deployment as your site's path will change and you need to create the workers with the new path."),
            DynamicField::make('shared_resources')
                ->text()
                ->label('Shared resouces')
                ->default('.env,storage')
                ->description('Comma separated list of resources to be shared between deployments'),
            DynamicField::make('history')
                ->text()
                ->label('Deployments to keep')
                ->default('10')
                ->description('This amount specifies how many previous deployments to keep for rollback purposes'),
        ]);
    }

    /**
     * @throws SSHError
     */
    public function handle(Request $request): void
    {
        $this->validate($request);

        $this->ssh = $this->site->server->ssh($this->site->user);

        $sharedResources = self::sharedResources(explode(',', (string) $request->input('shared_resources')));

        $this->ssh->exec(view('ssh.modern-deployment.enable', [
            'site' => $this->site,
            'sharedResources' => $sharedResources,
        ]), 'enable-modern-deployment', $this->site->id);

        $typeData = $this->site->type_data;
        $typeData['modern_deployment'] = true;
        $typeData['modern_deployment_shared_resources'] = $sharedResources;
        $typeData['modern_deployment_history'] = (int) $request->input('history');
        unset($typeData['env_path']);
        $this->site->type_data = $typeData;
        $this->site->path = $this->site->path.'/current';
        $this->site->save();

        $this->site->ensureDeploymentScriptsExist();

        $this->site->webserver()->updateVHost($this->site);

        $request->session()->flash('success', 'Modern deployment enabled!');
    }

    /**
     * @param  array<int, mixed>  $resources
     * @return array<int, string>
     */
    public static function sharedResources(array $resources): array
    {
        return self::normalizeSharedResources($resources)
            ->reject(fn (string $resource): bool => self::isUnsafeSharedResource($resource))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, mixed>  $resources
     */
    public static function hasUnsafeSharedResources(array $resources): bool
    {
        return self::normalizeSharedResources($resources)
            ->contains(fn (string $resource): bool => self::isUnsafeSharedResource($resource));
    }

    public static function validateSharedResources(string $attribute, mixed $value, Closure $fail): void
    {
        $values = explode(',', (string) $value);

        $rootEntries = collect($values)->contains(fn (string $value): bool => trim($value) !== '' && self::normalizeSharedResources([$value])->isEmpty());

        if ($rootEntries || self::hasUnsafeSharedResources($values)) {
            $fail(__('Shared resources must be relative paths inside the site.'));

            return;
        }

        $resources = collect(self::sharedResources($values));

        if ($resources->contains(fn (string $resource): bool => $resources->contains(fn (string $other): bool => str_starts_with($resource, $other.'/')))) {
            $fail(__('Shared resources cannot be nested inside each other.'));
        }
    }

    /**
     * @param  array<int, mixed>  $resources
     * @return Collection<int, non-empty-string>
     */
    private static function normalizeSharedResources(array $resources): Collection
    {
        return collect($resources)
            ->map(fn (mixed $resource): string => trim((string) $resource))
            ->map(fn (string $resource): string => (str_starts_with($resource, '/') ? '/' : '').implode('/', array_diff(array_map(trim(...), explode('/', $resource)), ['', '.'])))
            ->reject(fn (string $resource): bool => $resource === '');
    }

    private static function isUnsafeSharedResource(string $resource): bool
    {
        return str_starts_with($resource, '/') || in_array('..', explode('/', $resource), true);
    }

    private function validate(Request $request): void
    {
        Validator::make($request->all(), [
            'shared_resources' => ['bail', 'string', 'nullable', self::validateSharedResources(...)],
            'history' => ['required', 'integer', 'min:1'],
        ])->validate();
    }
}
