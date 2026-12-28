<?php

namespace App\Actions\Database;

use App\Models\Server;
use App\Services\Database\Database;
use Illuminate\Validation\ValidationException;

class ValidateGrantDatabases
{
    /**
     * Has to run before anything changes, because linking a user removes its old access first. It can ask the server, so
     * refresh a user that was read before it.
     *
     * @param  array<string>  $databases
     * @param  string  $field  The input that gets the error
     *
     * @throws ValidationException
     */
    public function validate(Server $server, array $databases, string $field): void
    {
        /** @var Database $handler */
        $handler = $server->database()->handler();
        $refused = $handler->ungrantableDatabases($databases);

        if ($refused !== []) {
            throw ValidationException::withMessages([
                $field => __("The database server can't grant access to :databases. A grant takes at most 64 characters, and each % and \\ in the name counts twice. Link the user to databases without such a name.", [
                    'databases' => implode(', ', $refused),
                ]),
            ]);
        }
    }
}
