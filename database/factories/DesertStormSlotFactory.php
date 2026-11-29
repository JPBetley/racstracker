<?php

namespace Database\Factories;

use App\Models\DesertStormMatch;
use App\Models\DesertStormSlot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DesertStormSlot>
 */
class DesertStormSlotFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'desert_storm_match_id' => DesertStormMatch::factory(),
            'position' => 1,
            'name' => fake()->words(2, true),
        ];
    }
}
