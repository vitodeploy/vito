<?php

namespace App\Actions\Site;

use App\Exceptions\SSHCommandError;
use App\Helpers\EnvParser;
use App\Models\Environment;
use App\Models\Site;
use App\RuntimePresets\LaravelRust;
use App\SSH\OS\OS;
use Illuminate\Support\Facades\DB;

class PrepareLaravelRustSite
{
    public function handle(Site $site): void
    {
        if ($site->modernDeploymentEnabled()) {
            return;
        }

        $envPath = $site->basePath().'/source/.env';
        $exists = $site->server->ssh($site->user)->exec(view('ssh.laravel-rust.has-env', ['path' => $envPath]));
        if (trim($exists) !== 'exists') {
            $examplePath = $site->basePath().'/source/.env.example';
            $hasExample = trim($site->server->ssh($site->user)->exec(view('ssh.laravel-rust.has-env', ['path' => $examplePath]))) === 'exists';
            $example = $hasExample ? $site->server->ssh($site->user)->clearLog()->exec(view('ssh.laravel-rust.read-example', ['path' => $examplePath, 'limit' => OS::READ_LIMIT])) : '';
            if (strlen($example) > OS::READ_LIMIT) {
                throw new SSHCommandError('The environment template is larger than '.OS::READ_LIMIT.' bytes.');
            }
            $parsed = EnvParser::parse($example);
            if (! EnvParser::isRepresentable($example, $parsed)) {
                throw new SSHCommandError('The environment template contains unsupported values. Use single-line values.');
            }
            $variables = collect($parsed)->keyBy('key');
            foreach ((new LaravelRust)->defaultVariables(new Environment, []) as $key => $variable) {
                if ($key !== 'APP_KEY' || empty($variables->get($key)['value'])) {
                    $variables->put($key, ['key' => $key, ...$variable]);
                }
            }
            $variables->put('APP_URL', ['key' => 'APP_URL', 'value' => 'http://'.$site->domain, 'is_secret' => false]);
            $temporary = $envPath.'.vito-initial';
            $site->server->ssh($site->user)->exec(view('ssh.laravel-rust.stage-env', ['path' => $temporary]));
            $site->server->os()->write($temporary, EnvParser::stringify($variables->values()->all()), $site->user);
            $site->server->ssh($site->user)->exec(view('ssh.laravel-rust.publish-env', ['path' => $envPath, 'temporary' => $temporary]), 'publish-native-env', $site->id);
            $site->env_variables = $variables->where('is_secret', true)->keys()->all();
        }

        $site->server->ssh($site->user)->exec(view('ssh.laravel-rust.prepare-storage', ['path' => $site->basePath().'/source']));
        $site->server->ssh($site->user)->exec(view('ssh.laravel-rust.prepare-release', ['path' => $site->basePath()]), 'prepare-native-release', $site->id);
        DB::transaction(function () use ($site): void {
            $site->type_data = [
                ...$site->type_data,
                'modern_deployment' => true,
                'modern_deployment_shared_resources' => ['.env', 'storage'],
                'modern_deployment_history' => 10,
            ];
            $site->path .= '/current';
            $site->jsonUpdate('type_data', 'env_path', $site->basePath().'/source/.env', save: false);
            $site->save();
            $scripts = (new LaravelRust)->defaultScripts();
            foreach (['build' => 'build', 'pre-flight' => 'pre-release'] as $name => $stage) {
                $site->deploymentScripts()->firstOrCreate(['name' => $name], [
                    'content' => $scripts[$stage],
                    'configs' => ['restart_workers' => $name === 'pre-flight'],
                ]);
            }
        });
        $site->webserver()->updateVHost($site);
    }
}
