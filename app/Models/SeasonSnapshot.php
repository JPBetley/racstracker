<?php

namespace App\Models;

use App\LastWar\Season\SeasonAlliance;
use App\LastWar\Season\SeasonRules;
use Database\Factories\SeasonSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Every alliance's spice standing in the season, as one refresh from the game read it.
 */
#[Fillable([
    'team_id', 'season_id', 'import_id', 'taken_at', 'round', 'ended', 'our_faction', 'factions',
    'server_ids', 'failed_reads', 'observed_since', 'alliances',
])]
class SeasonSnapshot extends Model
{
    /** @use HasFactory<SeasonSnapshotFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Season, $this>
     */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * Every alliance, in matchup order within each faction.
     *
     * @return Collection<int, SeasonAlliance>
     */
    public function standings(): Collection
    {
        $rules = $this->season?->rules() ?? SeasonRules::defaults();
        $overallRanks = $this->overallRanks();

        return collect($this->alliances)
            ->map(fn (array $row): SeasonAlliance => SeasonAlliance::fromArray($row, $rules, $overallRanks[$row['alliance_id']] ?? null))
            ->sortBy([['faction', 'asc'], ['matchupRank', 'asc']])
            ->values();
    }

    /**
     * Each alliance's place by spice across both factions, keyed by alliance ID.
     *
     * Alliances on equal spice share a place, and the next place is skipped. Alliances
     * with no spice read are left unranked.
     *
     * @return array<string, int>
     */
    private function overallRanks(): array
    {
        $spice = collect($this->alliances)
            ->filter(fn (array $row): bool => ($row['spice'] ?? null) !== null)
            ->mapWithKeys(fn (array $row): array => [$row['alliance_id'] => (int) $row['spice']]);

        return $spice
            ->map(fn (int $amount): int => 1 + $spice->filter(fn (int $other): bool => $other > $amount)->count())
            ->all();
    }

    /**
     * The faction's name as the season now has it, falling back to the name stored with the snapshot.
     */
    public function factionName(int $faction): string
    {
        return $this->season?->factions()[$faction] ?? $this->factions[$faction] ?? $this->factions[(string) $faction] ?? __('Faction :id', ['id' => $faction]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taken_at' => 'immutable_datetime',
            'observed_since' => 'immutable_datetime',
            'round' => 'integer',
            'ended' => 'boolean',
            'our_faction' => 'integer',
            'factions' => 'array',
            'server_ids' => 'array',
            'failed_reads' => 'array',
            'alliances' => 'array',
        ];
    }
}
