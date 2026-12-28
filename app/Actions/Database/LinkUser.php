<?php

namespace App\Actions\Database;

use App\Actions\EnvironmentAttachment\ValidateEnvironmentResource;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\EnvironmentAttachment;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LinkUser
{
    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $checked  The caller has validated the names for a grant, so nothing can refuse them half-way
     *
     * @throws ValidationException
     */
    public function link(DatabaseUser $databaseUser, array $input, ?EnvironmentAttachment $attachment = null, bool $checked = false): DatabaseUser
    {
        app(ValidateEnvironmentResource::class)->databaseUser($databaseUser, $attachment);
        $this->validate($databaseUser->server, $input);

        if (! isset($input['databases']) || ! is_array($input['databases'])) {
            $input['databases'] = [];
        }

        $dbs = Database::query()
            ->where('server_id', $databaseUser->server_id)
            ->whereIn('name', $input['databases'])
            ->count();
        if (count($input['databases']) !== $dbs) {
            throw ValidationException::withMessages(['databases' => __('Databases not found!')]);
        }
        if (! $checked) {
            app(ValidateGrantDatabases::class)->validate($databaseUser->server, $input['databases'], 'databases');
            $databaseUser->refresh();
        }

        /** @var Service $service */
        $service = $databaseUser->server->database();

        /** @var \App\Services\Database\Database $handler */
        $handler = $service->handler();

        $handler->unlink(
            $databaseUser->username,
            $databaseUser->host
        );

        $databaseUser->databases = $input['databases'];
        $databaseUser->save();

        $handler->link(
            $databaseUser->username,
            $databaseUser->host,
            $databaseUser->databases,
            $databaseUser->permission->value
        );

        $databaseUser->refresh();

        return $databaseUser;
    }

    private function validate(Server $server, array $input): void
    {
        Validator::make($input, [
            'databases.*' => [
                'nullable',
                Rule::exists('databases', 'name')->where('server_id', $server->id),
            ],
        ])->validate();
    }
}
