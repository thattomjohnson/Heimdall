<?php

namespace Database\Factories;

use App\Item;
use Illuminate\Database\Eloquent\Factories\Factory;

class ItemFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'title' => $this->faker->unique()->text(),
            'url' => $this->faker->unique()->url(),
        ];
    }

    /** heimdall-gusgato 0.10.0: an entry in the admin's app library. */
    public function library(): static
    {
        return $this->state(['user_id' => Item::LIBRARY_USER]);
    }
}
