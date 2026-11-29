<?php

namespace Database\Factories;

use App\Models\Season;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Season>
 */
class SeasonFactory extends Factory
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
            'game_season_id' => 3,
            'name' => 'Season 3',
            'faction_names' => [1 => 'Scarlet Legion', 2 => 'Golden Tribe'],
            'loss_main' => 0.10,
            'loss_ancillary' => 0.05,
            'max_ancillaries' => 4,
        ];
    }
}
