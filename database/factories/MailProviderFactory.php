<?php

namespace Database\Factories;

use App\Models\MailProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailProvider>
 */
class MailProviderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => $this->faker->unique()->slug(2),
            'data' => [],
            'is_active' => false,
        ];
    }
}
