<?php

namespace App\Actions\DesertStorm;

use App\Actions\Imports\StartImport;
use App\Enums\ImportType;
use App\Models\DesertStormMatch;
use App\Models\Import;
use App\Models\Team;
use App\Models\User;
use InvalidArgumentException;

class StartDesertStormSync
{
    public function __construct(private StartImport $startImport) {}

    /**
     * Queue a read of Desert Storm registrants or results from the game.
     *
     * Registrants are filed under the upcoming Friday and results under the most
     * recent Friday already played, both by server time.
     *
     * @throws InvalidArgumentException
     */
    public function handle(Team $team, User $creator, ImportType $type): Import
    {
        $matchOn = match ($type) {
            ImportType::DesertStormRegistrants => DesertStormMatch::upcomingMatchDate(now()),
            ImportType::DesertStormResults => DesertStormMatch::latestPlayedMatchDate(now()),
            default => throw new InvalidArgumentException("[{$type->value}] is not a Desert Storm sync."),
        };

        return $this->startImport->handle($team, $creator, $type, [
            'alliance_id' => $team->alliance_id,
            'match_on' => $matchOn->toDateString(),
        ]);
    }

    /**
     * Whether the team can read Desert Storm from the game at all.
     */
    public static function canSync(Team $team): bool
    {
        return filled($team->alliance_id) && $team->gameAccount()->exists();
    }
}
