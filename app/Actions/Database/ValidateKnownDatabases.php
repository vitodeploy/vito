<?php

namespace App\Actions\Database;

use App\Models\Service;
use Illuminate\Validation\ValidationException;

class ValidateKnownDatabases
{
    /**
     * For a user whose databases are granted again. A synced name can stand for a grant with wildcards, and granting it
     * as a database name would take the access away.
     *
     * @param  array<string>  $databases
     * @param  string  $field  The input that gets the error
     *
     * @throws ValidationException
     */
    public function validate(Service $service, array $databases, string $field): void
    {
        $unknown = array_diff($databases, $service->databases()->pluck('name')->all());

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                $field => __('Vito does not know these databases of the user: :databases. Sync the databases and the database users, or link the user to its databases again.', [
                    'databases' => implode(', ', $unknown),
                ]),
            ]);
        }
    }
}
