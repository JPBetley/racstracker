<?php

namespace App\Jobs\Imports;

use App\Actions\DesertStorm\RecordDesertStormResults;
use App\Enums\DesertStormSquad;
use App\Jobs\Imports\Concerns\RetriesGameFailures;
use App\Jobs\Imports\Concerns\SyncsRosterFromGame;
use App\LastWar\Game\DesertStormReader;
use App\LastWar\Game\Exceptions\GameClientException;
use App\Models\DesertStormMatch;
use Carbon\CarbonImmutable;
use RuntimeException;

class FetchDesertStormResults extends ImportStep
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
     * Refresh the roster, then record who played in each squad's match that Friday.
     *
     * Results come from the result mails, which the mailbox only keeps for about ten
     * days, so a run queued for an older Friday fails rather than reading a
     * mailbox that may have dropped them. A squad with no result mail is skipped and
     * reported, leaving any results already stored for it alone; if neither squad
     * has results the import fails so the retry run tries again.
     */
    protected function run(): void
    {
        $team = $this->import->team;
        $account = $team->gameAccount;
        $allianceId = $this->import->payload['alliance_id'] ?? $team->allianceId();
        $matchOn = CarbonImmutable::parse($this->import->payload['match_on'] ?? DesertStormMatch::latestPlayedMatchDate(now()));

        if ($account === null) {
            throw new RuntimeException("Team [{$team->slug}] has no bound game account.");
        }

        if (blank($allianceId)) {
            throw new RuntimeException("Team [{$team->slug}] has no Last War alliance ID configured.");
        }

        if (! $matchOn->isSameDay(DesertStormMatch::latestPlayedMatchDate(now()))) {
            $this->fail(new RuntimeException("The Desert Storm match of {$matchOn->toDateString()} is no longer the latest one played."));

            return;
        }

        try {
            ['members' => $members, 'results' => $results, 'expected' => $expected] = app(DesertStormReader::class)->readResults($account, $allianceId, $matchOn);
        } catch (GameClientException $e) {
            if (! self::isWorthRetrying($e)) {
                $this->fail($e);

                return;
            }

            throw $e;
        }

        $this->syncRoster($team, $members);

        $recorded = [];
        $unavailable = [];
        $mismatched = [];

        foreach (DesertStormSquad::cases() as $squad) {
            $players = $results[$squad->value] ?? null;

            if ($players === null) {
                $unavailable[] = $squad->value;

                continue;
            }

            $recorded[$squad->value] = app(RecordDesertStormResults::class)->handle($team, $matchOn, $squad, $players);

            // The history's head count should equal the mail's ranking; flag it if not.
            if (isset($expected[$squad->value]) && $expected[$squad->value] !== count($players)) {
                $mismatched[$squad->value] = ['history' => $expected[$squad->value], 'mail' => count($players)];
            }
        }

        $this->record([
            'match_on' => $matchOn->toDateString(),
            'squads' => $recorded,
            'unavailable' => $unavailable,
            ...($mismatched === [] ? [] : ['mismatched' => $mismatched]),
        ]);

        if ($recorded === []) {
            $this->fail(new RuntimeException("The game reported no Desert Storm results for the alliance for {$matchOn->toDateString()}."));
        }
    }
}
