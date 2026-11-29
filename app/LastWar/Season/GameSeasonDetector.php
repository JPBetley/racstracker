<?php

namespace App\LastWar\Season;

use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\Gsl\GslClient;
use App\Models\Team;
use Illuminate\Support\Facades\Cache;

/**
 * Asks the game's gate server which season the team's warzone is in.
 *
 * This is the check-version call every login starts with. It needs no login, so it
 * signs nobody out of the game. Answers are cached briefly; null means the gate could
 * not be reached, and 0 that no season is running.
 */
class GameSeasonDetector
{
    private const int CACHE_SECONDS = 600;

    public function __construct(private readonly GslClient $gsl) {}

    public function forTeam(Team $team): ?int
    {
        $zone = (string) $team->gameAccount?->zone;

        return Cache::remember("game-season:{$zone}", self::CACHE_SECONDS, function () use ($zone): ?int {
            try {
                return $this->gsl->checkVersion($zone)->seasonId;
            } catch (GameClientException) {
                return null;
            }
        });
    }
}
