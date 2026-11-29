<?php

namespace App\Console\Commands;

use App\Actions\DesertStorm\StartDesertStormSync;
use App\Enums\ImportType;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('import:desert-storm-results {--force : Read again even when both squads already have results}')]
#[Description('Queue a read of the latest Desert Storm results for every team with a bound game account')]
class SyncDesertStormResults extends Command
{
    /**
     * Queue the results read for every team that can sync from the game.
     *
     * This runs twice a weekend, the second time as a retry, so a team whose
     * squads both already have results is skipped rather than logged in again.
     */
    public function handle(StartDesertStormSync $startSync): int
    {
        $teams = Team::whereNotNull('alliance_id')->whereHas('gameAccount')->get();

        if ($teams->isEmpty()) {
            $this->info('No teams have a bound game account and alliance ID.');

            return self::SUCCESS;
        }

        $matchOn = DesertStormMatch::latestPlayedMatchDate(now())->toDateString();
        $queued = 0;

        foreach ($teams as $team) {
            $synced = $team->desertStormMatches()
                ->whereDate('match_on', $matchOn)
                ->whereNotNull('participants_synced_at')
                ->count();

            if ($synced >= 2 && ! $this->option('force')) {
                $this->line("Skipped team [{$team->slug}]: results for {$matchOn} are already in.");

                continue;
            }

            $creator = $team->owner();

            if ($creator === null) {
                $this->warn("Skipped team [{$team->slug}]: no owner to attribute the import to.");

                continue;
            }

            $startSync->handle($team, $creator, ImportType::DesertStormResults);
            $queued++;
        }

        $this->info("Queued {$queued} Desert Storm results import(s) for the match of {$matchOn}.");

        return self::SUCCESS;
    }
}
