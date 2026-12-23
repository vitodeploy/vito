<?php

namespace App\Actions\Script;

use App\Enums\ScriptExecutionStatus;
use App\Jobs\Script\ExecuteJob;
use App\Models\Script;
use App\Models\ScriptExecution;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ExecuteScript
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(Script $script, User $user, array $input): ScriptExecution
    {
        $server = Server::query()->whereKey($input['server'] ?? null)->first();
        if ($server && $user->cannot('update', $server)) {
            $server = null;
        }

        $this->validate($script, $server, $input);

        $variables = [];
        foreach ($script->getVariables() as $variable) {
            if (array_key_exists($variable, $input)) {
                $variables[$variable] = $input[$variable] ?? '';
            }
        }

        substitute_variables($script->content, $variables);

        $execution = new ScriptExecution([
            'script_id' => $script->id,
            'server_id' => $server->id,
            'user' => $input['user'],
            'variables' => $variables,
            'status' => ScriptExecutionStatus::EXECUTING,
        ]);
        $execution->save();

        $log = ServerLog::newLog($execution->server, 'script-'.$script->id.'-'.strtotime('now'));
        $log->save();

        $execution->server_log_id = $log->id;
        $execution->save();

        dispatch(new ExecuteJob($execution, $log))->onQueue('ssh');

        return $execution;
    }

    private function validate(Script $script, ?Server $server, array $input): void
    {
        $rules = [
            'server' => [
                'required',
                'integer',
                Rule::in([$server?->id]),
            ],
            'user' => [
                'required',
                Rule::in($server?->getSshUsers() ?? ['root']),
            ],
        ];

        foreach ($script->getVariables() as $variable) {
            $rules[$variable] = [
                'required',
                'string',
                'max:255',
            ];
        }

        Validator::make($input, $rules)->validate();
    }
}
