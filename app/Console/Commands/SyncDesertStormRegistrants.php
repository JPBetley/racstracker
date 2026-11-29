<?php

namespace App\Console\Commands;

use App\Actions\DesertStorm\StartDesertStormSync;
use App\Enums\ImportType;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('import:desert-storm-registrants')]
#[Description('Queue a read of the upcoming Desert Storm registrations for every team with a bound game account')]
class SyncDesertStormRegistrants extends Command
{
    /**
     * Queue the registrant read for every team that can sync from the game.
     */
    public function handle(StartDesertStormSync $startSync): int
    {
        $teams = Team::whereNotNull('alliance_id')->whereHas('gameAccount')->get();

        if ($teams->isEmpty()) {
            $this->info('No teams have a bound game account and alliance ID.');

            return self::SUCCESS;
        }

        $queued = 0;

        foreach ($teams as $team) {
            $creator = $team->owner();

            if ($creator === null) {
                $this->warn("Skipped team [{$team->slug}]: no owner to attribute the import to.");

                continue;
            }

            $startSync->handle($team, $creator, ImportType::DesertStormRegistrants);
            $queued++;
        }

        $matchOn = DesertStormMatch::upcomingMatchDate(now())->toDateString();
        $this->info("Queued {$queued} Desert Storm registrant import(s) for the match of {$matchOn}.");

        return self::SUCCESS;
    }
}
