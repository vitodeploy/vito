<?php

namespace App\Actions\Database;

use App\Actions\EnvironmentAttachment\ValidateEnvironmentResource;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\EnvironmentAttachment;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LinkUser
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function link(DatabaseUser $databaseUser, array $input, ?EnvironmentAttachment $attachment = null): DatabaseUser
    {
        app(ValidateEnvironmentResource::class)->databaseUser($databaseUser, $attachment);
        $this->validate($databaseUser, $input);

        if (! isset($input['databases']) || ! is_array($input['databases'])) {
            $input['databases'] = [];
        }

        $dbs = Database::query()
            ->where('server_id', $databaseUser->server_id)
            ->where('service_id', $databaseUser->service_id)
            ->whereIn('name', $input['databases'])
            ->count();
        if (count($input['databases']) !== $dbs) {
            throw ValidationException::withMessages(['databases' => __('Databases not found!')]);
        }

        $service = $databaseUser->service ?? throw ValidationException::withMessages([
            'databases' => __('The database service of this database user is no longer installed.'),
        ]);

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

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(DatabaseUser $databaseUser, array $input): void
    {
        Validator::make($input, [
            'databases.*' => [
                'nullable',
                Rule::exists('databases', 'name')
                    ->where('server_id', $databaseUser->server_id)
                    ->where('service_id', $databaseUser->service_id),
            ],
        ])->validate();
    }
}
