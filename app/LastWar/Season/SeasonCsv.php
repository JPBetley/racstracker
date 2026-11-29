<?php

namespace App\LastWar\Season;

use App\Models\SeasonSnapshot;

/**
 * Writes a season snapshot as CSV: one row per alliance, with every building combination's loss.
 *
 * `production_measured` is `yes` when the rate was measured on this refresh and `carried`
 * when it is the last measured rate, carried forward.
 */
class SeasonCsv
{
    /**
     * @param  resource  $handle
     */
    public function write(SeasonSnapshot $snapshot, $handle): void
    {
        $maxAncillaries = $snapshot->season?->rules()->maxAncillaries ?? (int) config('season.loss.max_ancillaries');
        $lossColumns = [];

        foreach (['held' => false, 'destroyed' => true] as $label => $main) {
            foreach (range(0, $maxAncillaries) as $ancillaries) {
                $lossColumns["loss_main_{$label}_{$ancillaries}_ancillaries"] = [$main, $ancillaries];
            }
        }

        fputcsv($handle, [
            'season', 'taken_at', 'round', 'faction', 'our_faction', 'matchup_rank', 'tier', 'spice_rank', 'overall_rank', 'abbr', 'name',
            'warzone', 'spice', 'spice_at_reset', 'power', 'production_per_hour', 'production_measured', 'ancillary_buildings',
            'full_wipe_loss', ...array_keys($lossColumns), 'alliance_id',
        ], escape: '');

        foreach ($snapshot->standings() as $alliance) {
            fputcsv($handle, [
                $snapshot->season?->name,
                $snapshot->taken_at->toIso8601String(),
                $snapshot->round,
                $snapshot->factionName($alliance->faction),
                $alliance->faction === $snapshot->our_faction ? 'yes' : 'no',
                $alliance->matchupRank,
                SeasonTiers::labelFor($alliance->matchupRank),
                $alliance->spiceRank,
                $alliance->overallRank,
                $alliance->abbr,
                $alliance->name,
                $alliance->warzone,
                $alliance->spice,
                $alliance->spiceAtReset,
                $alliance->power,
                $alliance->productionRate,
                $alliance->productionRate === null ? null : ($alliance->productionMeasured ? 'yes' : 'carried'),
                $alliance->ancillaries,
                $alliance->fullWipeLoss(),
                ...array_map(
                    fn (array $combo): ?int => $combo[1] <= $alliance->plannedAncillaries() ? $alliance->loss(...$combo) : null,
                    array_values($lossColumns),
                ),
                $alliance->allianceId,
            ], escape: '');
        }
    }
}
