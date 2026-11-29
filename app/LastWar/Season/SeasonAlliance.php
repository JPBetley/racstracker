<?php

namespace App\LastWar\Season;

/**
 * One alliance's standing in a season snapshot, with the spice it stands to lose.
 *
 * Each destroyed building costs the alliance a share of its spice: the main building
 * (Alliance Center) one share and each ancillary building another. Destroying the main
 * building also wins the battle. Losses are worked out on its current spice, since
 * that is what a battle takes from.
 *
 * `spiceRank` is the game's place for it within its own faction. `overallRank` is
 * worked out here across both factions by spice, since the game ranks only per faction.
 */
final readonly class SeasonAlliance
{
    public function __construct(
        public SeasonRules $rules,
        public string $allianceId,
        public string $abbr,
        public string $name,
        public int $faction,
        public int $matchupRank,
        public ?int $spiceRank,
        public ?int $warzone,
        public ?int $spice,
        public ?int $spiceAtReset,
        public ?int $power,
        public ?int $ancillaries,
        public ?int $productionRate,
        public bool $productionMeasured,
        public ?int $overallRank = null,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row, SeasonRules $rules, ?int $overallRank = null): self
    {
        return new self(
            rules: $rules,
            allianceId: $row['alliance_id'],
            abbr: $row['abbr'],
            name: $row['name'],
            faction: (int) $row['faction'],
            matchupRank: (int) $row['matchup_rank'],
            spiceRank: $row['spice_rank'] ?? null,
            warzone: $row['warzone'] ?? null,
            spice: $row['spice'] ?? null,
            spiceAtReset: $row['spice_at_reset'] ?? null,
            power: $row['power'] ?? null,
            ancillaries: $row['ancillaries'] ?? null,
            productionRate: $row['production_rate'] ?? null,
            productionMeasured: (bool) ($row['production_measured'] ?? false),
            overallRank: $overallRank,
        );
    }

    /**
     * Ancillary buildings to plan around: the known count, or the most an alliance can build.
     */
    public function plannedAncillaries(): int
    {
        return $this->ancillaries ?? $this->rules->maxAncillaries;
    }

    public function loss(bool $main, int $ancillaries): int
    {
        return (int) round(($this->spice ?? 0) * $this->rules->share($main, $ancillaries));
    }

    /**
     * Spice lost to a full wipe: the main building and every ancillary.
     */
    public function fullWipeLoss(): int
    {
        return $this->loss(true, $this->plannedAncillaries());
    }

    /**
     * Every building combination, from nothing lost to a full wipe.
     *
     * @return list<array{main: bool, ancillaries: int, share: float, loss: int}>
     */
    public function lossBreakdown(): array
    {
        $rows = [];

        foreach ([false, true] as $main) {
            foreach (range(0, $this->plannedAncillaries()) as $ancillaries) {
                $rows[] = [
                    'main' => $main,
                    'ancillaries' => $ancillaries,
                    'share' => $this->rules->share($main, $ancillaries),
                    'loss' => $this->loss($main, $ancillaries),
                ];
            }
        }

        return $rows;
    }
}
