<?php

namespace App\Jobs\Imports;

use App\Actions\DesertStorm\RecordDesertStormRegistrants;
use App\Jobs\Imports\Concerns\RetriesGameFailures;
use App\Jobs\Imports\Concerns\SyncsRosterFromGame;
use App\LastWar\Game\DesertStormReader;
use App\LastWar\Game\Exceptions\GameClientException;
use App\Models\DesertStormMatch;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

class FetchDesertStormRegistrants extends ImportStep
{
    use RetriesGameFailures, SyncsRosterFromGame;

    /**
     * Every attempt is a fresh login that kicks whoever is playing the account, so
     * only one spaced-out retry is allowed, and only for failures that might pass.
     */
    public int $tries = 2;

    /**
     * Wait before retrying, in seconds per attempt.
     *
     * @var array<int, int>
     */
    public array $backoff = [300];

    /**
     * Refresh the roster, then record both squads' registrants for the upcoming match.
     *
     * The game only shows the registrations in progress, so a run that starts after
     * the match it was queued for has been played fails rather than filing the next
     * week's sign-ups under the old match.
     */
    protected function run(): void
    {
        $team = $this->import->team;
        $account = $team->gameAccount;
        $allianceId = $this->import->payload['alliance_id'] ?? $team->allianceId();
        $matchOn = CarbonImmutable::parse($this->import->payload['match_on'] ?? DesertStormMatch::upcomingMatchDate(now()));

        if ($account === null) {
            throw new RuntimeException("Team [{$team->slug}] has no bound game account.");
        }

        if (blank($allianceId)) {
            throw new RuntimeException("Team [{$team->slug}] has no Last War alliance ID configured.");
        }

        if (! $matchOn->isSameDay(DesertStormMatch::upcomingMatchDate(now()))) {
            $this->fail(new RuntimeException("The Desert Storm match of {$matchOn->toDateString()} is no longer the upcoming one."));

            return;
        }

        try {
            ['members' => $members, 'registrants' => $registrants] = app(DesertStormReader::class)->readRegistrants($account, $allianceId);
        } catch (GameClientException $e) {
            if (! self::isWorthRetrying($e)) {
                $this->fail($e);

                return;
            }

            throw $e;
        }

        $this->syncRoster($team, $members);

        try {
            $counts = app(RecordDesertStormRegistrants::class)->handle($team, $matchOn, $registrants);
        } catch (InvalidArgumentException $e) {
            $this->fail($e);

            return;
        }

        $this->record([
            'match_on' => $matchOn->toDateString(),
            'squads' => $counts,
            'total' => count($registrants),
        ]);
    }
}
