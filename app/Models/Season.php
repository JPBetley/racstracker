<?php

namespace App\Models;

use App\LastWar\Season\SeasonRules;
use Database\Factories\SeasonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One season of the faction spice war, as the team set it up: what the factions are
 * called and how much spice each destroyed building costs.
 *
 * `game_season_id` is the season the game's gate server reports. It is filled in from
 * the first refresh when the season was set up without it, and a refresh that sees a
 * different one stops and asks for the new season to be set up.
 */
#[Fillable(['team_id', 'game_season_id', 'name', 'faction_names', 'loss_main', 'loss_ancillary', 'max_ancillaries'])]
class Season extends Model
{
    /** @use HasFactory<SeasonFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<SeasonSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(SeasonSnapshot::class);
    }

    public function rules(): SeasonRules
    {
        return new SeasonRules((float) $this->loss_main, (float) $this->loss_ancillary, (int) $this->max_ancillaries);
    }

    /**
     * Faction names keyed by `campId`.
     *
     * @return array<int, string>
     */
    public function factions(): array
    {
        $names = [];

        foreach ($this->faction_names as $id => $name) {
            $names[(int) $id] = (string) $name;
        }

        ksort($names);

        return $names;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'game_season_id' => 'integer',
            'faction_names' => 'array',
            'loss_main' => 'decimal:4',
            'loss_ancillary' => 'decimal:4',
            'max_ancillaries' => 'integer',
        ];
    }
}
