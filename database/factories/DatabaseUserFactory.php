<?php

namespace Database\Factories;

use App\Models\DatabaseUser;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabaseUser>
 */
class DatabaseUserFactory extends Factory
{
    protected $model = DatabaseUser::class;

    public function definition(): array
    {
        return [
            'server_id' => 1,
            'username' => $this->faker->userName,
            'password' => 'password',
            'databases' => [],
            'permission' => 'admin',
            'host' => '%',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (DatabaseUser $model): void {
            if (! array_key_exists('service_id', $model->getAttributes())) {
                $model->service_id = Server::query()->find($model->server_id)?->database()?->id;
            }
        });
    }
}
