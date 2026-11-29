<?php

namespace App\LastWar\Season;

use App\Models\Season;
use App\Models\SeasonSnapshot;
use DateTimeInterface;

/**
 * Turns the raw reads of a season snapshot into each alliance's standing.
 *
 * Spice is the live ranking score. The faction screen's `resourceNum` only moves at the
 * daily reset, so it is kept for reference and to work out how many ancillary buildings
 * an alliance has unlocked: its `canRobNum` is that figure times the loss for every
 * building it has. Both change as each alliance levels its Alliance Center, so they
 * are read fresh on every refresh.
 *
 * Production is measured, never assumed: the spice an alliance gained since the
 * season's previous snapshot, less battle loot, over the hours between them. That
 * follows each alliance's own Alliance Center and city levels. When a refresh cannot
 * measure it (too soon after the last, or a battle may still be moving spice), the last
 * measured rate is carried forward.
 */
class SeasonStandingsBuilder
{
    /**
     * Battles last under an hour; a round that started more recently may still be moving spice.
     */
    private const int BATTLE_SECONDS = 3600;

    /**
     * Refreshes closer together than this are too noisy to measure production from.
     */
    private const float MIN_HOURS = 0.5;

    /**
     * @param  array{round: int|null, server_ids: list<int>, reads: list<array{command: string, params: array<string, int|string>, reply: array<string, mixed>|null, error: string|null}>}  $snapshot
     * @return array{
     *     round: int|null,
     *     ended: bool,
     *     our_faction: int|null,
     *     factions: array<int, string>,
     *     server_ids: list<int>,
     *     failed_reads: list<string>,
     *     observed_since: string|null,
     *     alliances: list<array<string, mixed>>,
     * }|null  null when the game has no season running
     */
    public function build(array $snapshot, DateTimeInterface $takenAt, Season $season, ?SeasonSnapshot $previous = null, ?string $ourAllianceId = null): ?array
    {
        $reads = $snapshot['reads'];
        $rules = $season->rules();
        $activity = $this->reply($reads, 'lw.camp.declare.war.act.info')['actObj'] ?? null;
        $factionLists = [];
        $rankings = [];

        foreach (array_keys(config('season.rankings')) as $campId) {
            $factionLists[$campId] = $this->reply($reads, 'lw.camp.declare.war.camp.info', ['campId' => $campId])['list'] ?? [];
            $rankings[$campId] = $this->reply($reads, 'lw.season.rank.info', ['rank_type' => config("season.rankings.{$campId}")])['rank'] ?? [];
        }

        if (array_filter($factionLists) === [] && array_filter($rankings) === []) {
            return null;
        }

        $observed = $this->observedWindow($reads, $activity, $takenAt, $previous);
        $carried = $previous === null ? [] : array_column($previous->alliances, 'production_rate', 'alliance_id');
        $alliances = [];

        foreach (array_keys($factionLists) as $campId) {
            $alliances = [...$alliances, ...$this->faction($campId, $factionLists[$campId], $rankings[$campId], $rules, $observed, $carried)];
        }

        $ourFaction = collect($alliances)->firstWhere('alliance_id', $ourAllianceId)['faction']
            ?? (isset($activity['campId']) ? (int) $activity['campId'] : null);

        return [
            'round' => $snapshot['round'],
            'ended' => (bool) ($activity['isEnd'] ?? false),
            'our_faction' => $ourFaction,
            'factions' => $season->factions(),
            'server_ids' => $snapshot['server_ids'],
            'failed_reads' => array_values(array_unique(array_column(array_filter($reads, fn (array $read): bool => $read['error'] !== null), 'command'))),
            'observed_since' => $observed === null ? null : $previous->taken_at->toIso8601String(),
            'alliances' => $alliances,
        ];
    }

    /**
     * One faction's alliances, ranked as the declaration screen ranks them for matchups.
     * Alliances on the spice ranking but missing from that screen follow, by spice.
     *
     * @param  list<array<string, mixed>>  $factionList
     * @param  list<array<string, mixed>>  $ranking
     * @param  array{hours: float, previous: array<string, int>, loot: array<string, int>}|null  $observed
     * @param  array<string, int|null>  $carried  the previous snapshot's production rates
     * @return list<array<string, mixed>>
     */
    private function faction(int $campId, array $factionList, array $ranking, SeasonRules $rules, ?array $observed, array $carried): array
    {
        $listed = collect($factionList)->keyBy('allianceId');
        $ranked = collect($ranking)->keyBy('allianceId');
        $ids = $listed->sortBy('rank')->keys()->merge($ranked->keys()->diff($listed->keys()))->all();
        $maxListedRank = (int) $listed->max('rank');
        $unlisted = 0;
        $rows = [];

        foreach ($ids as $id) {
            $entry = $listed->get($id);
            $rank = $ranked->get($id);
            $base = $entry ?? $rank;
            $atReset = isset($entry['resourceNum']) ? (int) $entry['resourceNum'] : null;
            $spice = isset($rank['score']) ? (int) $rank['score'] : $atReset;
            $measured = $this->observedRate($id, $spice, $observed);

            $rows[] = [
                'alliance_id' => $id,
                'abbr' => (string) ($base['abbr'] ?? ''),
                'name' => (string) ($base['name'] ?? ''),
                'faction' => $campId,
                'matchup_rank' => $entry !== null ? (int) $entry['rank'] : $maxListedRank + ++$unlisted,
                'spice_rank' => isset($rank['rank']) ? (int) $rank['rank'] : null,
                'warzone' => isset($base['serverId']) ? (int) $base['serverId'] : null,
                'spice' => $spice,
                'spice_at_reset' => $atReset,
                'power' => isset($entry['power']) ? (int) $entry['power'] : null,
                'ancillaries' => $this->ancillaries($entry, $rules),
                'production_rate' => $measured ?? (isset($carried[$id]) ? (int) $carried[$id] : null),
                'production_measured' => $measured !== null,
            ];
        }

        return $rows;
    }

    /**
     * Ancillary buildings, from the share of the reset spice the faction screen says can be taken.
     *
     * @param  array<string, mixed>|null  $entry
     */
    private function ancillaries(?array $entry, SeasonRules $rules): ?int
    {
        $atReset = (int) ($entry['resourceNum'] ?? 0);

        if ($atReset <= 0 || ! isset($entry['canRobNum'])) {
            return null;
        }

        return $rules->ancillariesFromShare((int) $entry['canRobNum'] / $atReset);
    }

    /**
     * What a measured rate needs: the previous spice, the hours since, and loot moved
     * in between. Null when there is no previous snapshot, it is too recent, a battle may
     * still be running, or the battle history of a round fought in between is missing.
     *
     * @param  list<array<string, mixed>>  $reads
     * @param  array<string, mixed>|null  $activity
     * @return array{hours: float, previous: array<string, int>, loot: array<string, int>}|null
     */
    private function observedWindow(array $reads, ?array $activity, DateTimeInterface $takenAt, ?SeasonSnapshot $previous): ?array
    {
        if ($previous === null) {
            return null;
        }

        $hours = ($takenAt->getTimestamp() - $previous->taken_at->getTimestamp()) / 3600;

        if ($hours < self::MIN_HOURS) {
            return null;
        }

        $loot = [];

        foreach ($activity['timeInfos'] ?? [] as $time) {
            $startsAt = intdiv((int) ($time['declareTime'] ?? 0), 1000);

            if ($startsAt <= $previous->taken_at->getTimestamp() || $startsAt > $takenAt->getTimestamp()) {
                continue;
            }

            $history = $this->reply($reads, 'lw.camp.battle.history', ['round' => (int) $time['round']]);

            if ($history === null || $takenAt->getTimestamp() - $startsAt < self::BATTLE_SECONDS) {
                return null;
            }

            foreach ($history['list'] ?? [] as $battle) {
                foreach ($battle['alResChangeInfo'] ?? [] as $allianceId => $change) {
                    $loot[$allianceId] = ($loot[$allianceId] ?? 0) + (int) $change;
                }
            }
        }

        return [
            'hours' => $hours,
            'previous' => array_column($previous->alliances, 'spice', 'alliance_id'),
            'loot' => $loot,
        ];
    }

    /**
     * @param  array{hours: float, previous: array<string, int>, loot: array<string, int>}|null  $observed
     */
    private function observedRate(string $allianceId, ?int $spice, ?array $observed): ?int
    {
        $before = $observed['previous'][$allianceId] ?? null;

        if ($observed === null || $spice === null || $before === null) {
            return null;
        }

        return max(0, (int) round(($spice - $before - ($observed['loot'][$allianceId] ?? 0)) / $observed['hours']));
    }

    /**
     * The reply of the first successful read of a command whose params include `$params`.
     *
     * @param  list<array<string, mixed>>  $reads
     * @param  array<string, int|string>  $params
     * @return array<string, mixed>|null
     */
    private function reply(array $reads, string $command, array $params = []): ?array
    {
        foreach ($reads as $read) {
            if ($read['command'] === $command && $read['reply'] !== null && array_intersect_assoc($params, $read['params']) === $params) {
                return $read['reply'];
            }
        }

        return null;
    }
}
