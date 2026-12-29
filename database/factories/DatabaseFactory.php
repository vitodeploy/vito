<?php

namespace Database\Factories;

use App\Enums\DatabaseStatus;
use App\Models\Database;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Database>
 */
class DatabaseFactory extends Factory
{
    protected $model = Database::class;

    public function definition(): array
    {
        return [
            'server_id' => 1,
            'name' => $this->faker->userName,
            'status' => DatabaseStatus::READY,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Database $model): void {
            if (! array_key_exists('service_id', $model->getAttributes())) {
                $model->service_id = Server::query()->find($model->server_id)?->database()?->id;
            }
        });
    }
}
