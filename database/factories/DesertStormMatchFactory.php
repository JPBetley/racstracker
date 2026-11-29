<?php

namespace Database\Factories;

use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DesertStormMatch>
 */
class DesertStormMatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'squad' => DesertStormSquad::A,
            'match_on' => CarbonImmutable::parse('last friday')->toDateString(),
        ];
    }

    /**
     * Set the match for the given Friday.
     */
    public function on(string $date): static
    {
        return $this->state(fn (array $attributes) => ['match_on' => $date]);
    }

    /**
     * Set the match for the given squad.
     */
    public function squad(DesertStormSquad $squad): static
    {
        return $this->state(fn (array $attributes) => ['squad' => $squad]);
    }

    /**
     * Mark the registrant list as read.
     */
    public function withRegistrants(): static
    {
        return $this->state(fn (array $attributes) => ['registrants_synced_at' => now()]);
    }

    /**
     * Mark the results as read.
     */
    public function withResults(): static
    {
        return $this->state(fn (array $attributes) => [
            'registrants_synced_at' => now(),
            'participants_synced_at' => now(),
        ]);
    }
}
