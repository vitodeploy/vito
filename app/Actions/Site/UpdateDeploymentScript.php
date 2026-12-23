<?php

namespace App\Actions\Site;

use App\Models\DeploymentScript;
use Illuminate\Support\Facades\Validator;

class UpdateDeploymentScript
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function update(DeploymentScript $deploymentScript, array $input): void
    {
        Validator::make($input, [
            'script' => ['required', 'string'],
            'reload_php_fpm' => ['sometimes', 'boolean'],
        ])->validate();

        $deploymentScript->content = $input['script'];
        $deploymentScript->jsonUpdate('configs', 'restart_workers', $input['restart_workers'] ?? false, false);
        if (array_key_exists('reload_php_fpm', $input)) {
            $deploymentScript->jsonUpdate('configs', 'reload_php_fpm', (bool) $input['reload_php_fpm'], false);
        }
        $deploymentScript->save();
    }
}
