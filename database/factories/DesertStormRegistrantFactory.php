<?php

namespace Database\Factories;

use App\Enums\DesertStormRole;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DesertStormRegistrant>
 */
class DesertStormRegistrantFactory extends Factory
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
            'uid' => (string) fake()->unique()->numberBetween(100_000, 999_999_999),
            'name' => fake()->unique()->userName(),
            'role' => DesertStormRole::Starter,
            'hero_power' => fake()->numberBetween(10_000_000, 90_000_000),
            'power' => fake()->numberBetween(50_000_000, 200_000_000),
            'army_power' => fake()->numberBetween(10_000_000, 90_000_000),
        ];
    }

    /**
     * Register the player as a substitute.
     */
    public function sub(): static
    {
        return $this->state(fn (array $attributes) => ['role' => DesertStormRole::Sub]);
    }

    /**
     * Record the player as having taken the field.
     */
    public function played(int $score = 1_000): static
    {
        return $this->state(fn (array $attributes) => ['played' => true, 'score' => $score]);
    }

    /**
     * Record the player as having missed the match.
     */
    public function missed(): static
    {
        return $this->state(fn (array $attributes) => ['played' => false, 'score' => null]);
    }
}
