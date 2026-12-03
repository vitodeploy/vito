<?php

namespace App\Actions\Site;

use App\Helpers\EnvParser;
use App\Models\Environment;
use App\Models\Site;
use App\RuntimePresets\LaravelRust;
use Illuminate\Support\Facades\DB;

class PrepareLaravelRustSite
{
    public function handle(Site $site): void
    {
        if ($site->modernDeploymentEnabled()) {
            return;
        }

        $ssh = $site->server->ssh($site->user);
        $envPath = $site->path.'/.env';
        $exists = $ssh->exec(view('ssh.laravel-rust.has-env', ['path' => $envPath]));
        if (trim($exists) !== 'exists') {
            $ssh->exec(view('ssh.laravel.ensure-env', ['envPath' => $envPath, 'examplePath' => $site->path.'/.env.example']));
            $variables = collect(EnvParser::parse($site->server->os()->readFile($envPath)))->keyBy('key');
            foreach ((new LaravelRust)->defaultVariables(new Environment, []) as $key => $variable) {
                if ($key !== 'APP_KEY' || empty($variables->get($key)['value'])) {
                    $variables->put($key, ['key' => $key, ...$variable]);
                }
            }
            $variables->put('APP_URL', ['key' => 'APP_URL', 'value' => 'http://'.$site->domain, 'is_secret' => false]);
            app(UpdateEnv::class)->update($site, ['env' => EnvParser::stringify($variables->values()->all())]);
        }

        $ssh->exec(view('ssh.laravel-rust.prepare-storage', ['path' => $site->path]));
        $ssh->exec(view('ssh.modern-deployment.enable', ['site' => $site, 'sharedResources' => ['.env', 'storage']]), 'enable-modern-deployment', $site->id);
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
