<?php

namespace Database\Factories;

use App\Models\Season;
use App\Models\SeasonSnapshot;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;

/**
 * @extends Factory<SeasonSnapshot>
 */
class SeasonSnapshotFactory extends Factory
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
            'season_id' => fn (array $attributes) => Season::factory()->create(['team_id' => $attributes['team_id']])->id,
            'taken_at' => Date::now(),
            'round' => 7,
            'ended' => false,
            'our_faction' => 1,
            'factions' => [1 => 'Scarlet Legion', 2 => 'Golden Tribe'],
            'server_ids' => [1919, 1903],
            'failed_reads' => [],
            'alliances' => [
                self::alliance(['alliance_id' => 'ours', 'abbr' => 'RACS', 'name' => 'Supreme Resistance', 'faction' => 1, 'matchup_rank' => 3, 'spice' => 6_000_000]),
                self::alliance(['alliance_id' => 'theirs', 'abbr' => 'HmH', 'name' => 'Hades Makes History', 'faction' => 2, 'matchup_rank' => 4, 'spice' => 4_500_000, 'warzone' => 1903]),
            ],
        ];
    }

    /**
     * One alliance row in the shape the standings builder stores.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function alliance(array $overrides = []): array
    {
        return [
            'alliance_id' => 'alliance',
            'abbr' => 'ABC',
            'name' => 'Alliance',
            'faction' => 1,
            'matchup_rank' => 1,
            'spice_rank' => $overrides['matchup_rank'] ?? 1,
            'warzone' => 1919,
            'spice' => 5_000_000,
            'spice_at_reset' => 4_900_000,
            'power' => 17_000_000_000,
            'ancillaries' => 4,
            'production_rate' => 4200,
            'production_measured' => true,
            ...$overrides,
        ];
    }
}
