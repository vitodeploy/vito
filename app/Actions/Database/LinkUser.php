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
     * @param  bool  $checked  The caller has validated the names for a grant, so nothing can refuse them half-way
     *
     * @throws ValidationException
     */
    public function link(DatabaseUser $databaseUser, array $input, ?EnvironmentAttachment $attachment = null, bool $checked = false): DatabaseUser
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
        if (! $checked) {
            $serviceId = $databaseUser->service_id;
            app(ValidateGrantDatabases::class)->validate($service, $input['databases'], 'databases');
            $databaseUser->refresh();
            if ($databaseUser->service_id !== $serviceId) {
                throw ValidationException::withMessages([
                    'databases' => __('The access of this user has just changed. Try again.'),
                ]);
            }
            $service = $databaseUser->service ?? $service;
        }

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
