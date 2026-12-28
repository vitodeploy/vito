<?php

namespace App\Actions\Server;

use App\Enums\OperatingSystem;
use App\Jobs\Server\InstallJob;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerProvider;
use App\Models\User;
use App\ServerProviders\Custom;
use App\Services\Database\AbstractDatabase;
use App\ValidationRules\RestrictedIPAddressesRule;
use App\ValidationRules\ServiceVersionAvailableRule;
use Closure;
use Exception;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateServer
{
    protected Server $server;

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $creator, Project $project, array $input): Server
    {
        $this->validate($creator, $project, $input);

        if ($input['provider'] == Custom::id()) {
            app(CheckServerAddress::class)->ensureFree($input['ip'], (int) $input['port']);
        }

        if ($input['provider'] != 'custom' && isset($input['server_provider'])) {
            $provider = ServerProvider::query()->findOrFail($input['server_provider']);
            if ($creator->cannot('view', $provider)) {
                abort(403, 'You do not have permission to use this server provider.');
            }
        }

        $this->server = new Server([
            'project_id' => $project->id,
            'user_id' => $creator->id,
            'name' => $input['name'],
            'ssh_user' => $this->defaultUser($input),
            'ip' => $input['ip'] ?? '',
            'port' => $input['port'] ?? 22,
            'os' => $input['os'],
            'provider' => $input['provider'],
            'authentication' => [
                'user' => config('core.ssh_user'),
                'pass' => Str::random(15),
                'root_pass' => Str::random(15),
            ],
            'progress' => 0,
            'progress_step' => 'Initializing',
        ]);

        try {
            if ($this->server->provider != 'custom') {
                $this->server->provider_id = $input['server_provider'];
            }

            $this->server->provider_data = $this->server->provider()->data($input);

            $this->server->save();

            $this->server->provider()->create();

            $this->createServices($input);

            dispatch(new InstallJob($this->server))->onQueue('ssh');

            $this->server->refresh();

            return $this->server;
        } catch (Exception $e) {
            $this->server->delete();

            throw ValidationException::withMessages([
                'provider' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function defaultUser(array $input): string
    {
        $provider = config('server-provider.providers')[$input['provider']] ?? [];
        $debianUser = OperatingSystem::from($input['os'])->isDebian() ? ($provider['debian_default_user'] ?? null) : null;

        return $debianUser ?? $provider['default_user'] ?? 'root';
    }

    private function validate(User $creator, Project $project, array $input): void
    {
        $rules = [
            'provider' => [
                'required',
                Rule::in(array_keys(config('server-provider.providers'))),
            ],
            'name' => [
                'required',
            ],
            'os' => [
                'required',
                Rule::in(array_intersect(
                    is_string($input['provider'] ?? null)
                        ? config('server-provider.providers')[$input['provider']]['operating_systems'] ?? config('core.operating_systems')
                        : config('core.operating_systems'),
                    config('core.operating_systems'),
                )),
            ],
            'server_provider' => [
                Rule::when(fn (): bool => isset($input['provider']) && $input['provider'] != Custom::id(), [
                    'required',
                    Rule::exists('server_providers', 'id')->where('user_id', $creator->id)->where(function (Builder $query) use ($project): void {
                        $query->where('project_id', $project->id)
                            ->orWhereNull('project_id');
                    }),
                ]),
            ],
            'ip' => [
                Rule::when(fn (): bool => isset($input['provider']) && $input['provider'] == Custom::id(), [
                    'required',
                    'ip',
                    new RestrictedIPAddressesRule,
                ]),
            ],
            'port' => [
                Rule::when(fn (): bool => isset($input['provider']) && $input['provider'] == Custom::id(), [
                    'required',
                    'integer',
                    'min:1',
                    'max:65535',
                ]),
            ],
            'services' => [
                'array',
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }
                    $installed = [];
                    foreach ($value as $service) {
                        $name = is_array($service) ? ($service['name'] ?? null) : null;
                        if (! is_string($name) || config("service.services.$name.type") !== 'database') {
                            continue;
                        }
                        $error = AbstractDatabase::clashError($name, $installed);
                        if ($error) {
                            $fail($error);
                        }
                        $installed[] = $name;
                    }
                },
            ],
            'services.*.type' => [
                'string',
                Rule::in(collect(config('service.services'))->pluck('type')->toArray()),
            ],
            'services.*.name' => [
                'string',
                Rule::in(array_keys(config('service.services'))),
            ],
            'services.*.version' => [
                'string',
                Rule::in(collect(config('service.services'))->pluck('versions')->flatten()->toArray()),
                new ServiceVersionAvailableRule(is_string($input['os'] ?? null) ? OperatingSystem::tryFrom($input['os']) : null),
            ],
        ];

        Validator::make($input, array_merge($rules, $this->providerRules($input)))->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<string>>
     */
    private function providerRules(array $input): array
    {
        if (
            ! isset($input['provider']) ||
            ! isset($input['server_provider']) ||
            ! config('server-provider.providers.'.$input['provider']) ||
            $input['provider'] == Custom::id()
        ) {
            return [];
        }

        $server = new Server([
            'provider' => $input['provider'],
            'provider_id' => $input['server_provider'],
        ]);

        return $server->provider()->createRules($input);
    }

    private function createServices(array $input): void
    {
        $this->server->services()->forceDelete();

        $services = $input['services'] ?? [];

        foreach ($services as $service) {
            $this->server->services()->create([
                'type' => $service['type'],
                'name' => $service['name'],
                'version' => $service['version'],
            ]);
        }

        $this->server->services()->where('type', '=', 'database')
            ->where('id', '!=', $this->server->services()->where('type', '=', 'database')->orderBy('id')->value('id'))
            ->update(['is_default' => 0]);

        $this->server->services()->where('type', '=', 'php')->update(['is_default' => 0]);
        $this->server->services()
            ->where('type', '=', 'php')
            ->orderBy('version', 'desc')
            ->first()
            ?->update(['is_default' => 1]);
    }
}
