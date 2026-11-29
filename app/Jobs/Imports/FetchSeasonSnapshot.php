<?php

namespace App\Jobs\Imports;

use App\LastWar\Game\SeasonReader;
use App\LastWar\Season\SeasonStandingsBuilder;
use Illuminate\Support\Facades\Date;
use RuntimeException;

class FetchSeasonSnapshot extends ImportStep
{
    /**
     * Every attempt is a fresh login that kicks whoever is playing the account. The
     * refresh is started by hand, so a failure is shown and left for the user to retry.
     */
    public int $tries = 1;

    /**
     * The managed queue stops a job at about 90 seconds; the reads take well under that.
     */
    public int $timeout = 85;

    /**
     * Read the season from the game and store every alliance's standing in the team's
     * current season.
     *
     * Battle history is only read for rounds fought since the season's previous snapshot,
     * which measuring production needs to set loot aside, so the login stays short however
     * far the season has run. Nothing is stored, and the outcome is recorded instead, when
     * the game has no season running (`off_season`) or the gate reports a different season
     * from the one set up (`new_season`), which then needs setting up first.
     */
    protected function run(): void
    {
        $team = $this->import->team;
        $account = $team->gameAccount;
        $season = $team->currentSeason();

        if ($account === null) {
            throw new RuntimeException("Team [{$team->slug}] has no bound game account.");
        }

        if ($season === null) {
            throw new RuntimeException('Set up the season before refreshing.');
        }

        $previous = $season->snapshots()->latest('taken_at')->first();

        $snapshot = app(SeasonReader::class)->snapshot(
            $account,
            (float) config('season.pause_seconds'),
            readHistory: $previous !== null,
            historySince: $previous?->taken_at,
        );

        $gameSeason = $snapshot['game_season_id'] ?? null;
        $summary = ['game_season_id' => $gameSeason, 'reads' => count($snapshot['reads']), 'failed_reads' => count(array_filter($snapshot['reads'], fn (array $read): bool => $read['error'] !== null))];

        if ($gameSeason !== null && $season->game_season_id !== null && $gameSeason > 0 && $gameSeason !== $season->game_season_id) {
            $this->record([...$summary, 'new_season' => true]);

            return;
        }

        $takenAt = Date::now();
        $standings = $gameSeason === 0 ? null : app(SeasonStandingsBuilder::class)->build($snapshot, $takenAt, $season, $previous, $team->allianceId());

        if ($standings === null) {
            $this->record([...$summary, 'off_season' => true]);

            return;
        }

        if ($season->game_season_id === null && $gameSeason !== null) {
            $season->update(['game_season_id' => $gameSeason]);
        }

        $saved = $season->snapshots()->create([
            ...$standings,
            'team_id' => $team->id,
            'import_id' => $this->import->id,
            'taken_at' => $takenAt,
        ]);

        $this->record([...$summary, 'season_snapshot_id' => $saved->id, 'alliances' => count($standings['alliances'])]);
    }
}
