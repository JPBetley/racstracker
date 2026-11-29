<?php

namespace App\LastWar\Game;

use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\Exceptions\SessionEndedException;
use App\LastWar\Game\Sfs\SfsArray;
use App\LastWar\Game\Sfs\SfsObject;
use App\Models\GameAccount;
use Closure;
use DateTimeInterface;

/**
 * Reads a season spice war snapshot in one login: factions, each alliance's spice
 * (Gold Dust), the spice rankings and the conquest battle history, plus the season the
 * gate server reported at check-version.
 *
 * Every read is one the client sends when its own season screens open, and reads are
 * spaced out so the session looks like a player browsing. A failed read is recorded and
 * the rest still run, so one bad read never costs another login. Command names and
 * params come from the game client's scripts and have been confirmed against the live game.
 */
class SeasonReader
{
    /**
     * `lw.camp.battle.history` type for every battle in a round (1 is the player's own alliance).
     */
    private const int ALL_BATTLES = 0;

    public function __construct(private readonly GameClient $client) {}

    /**
     * Log in once and run every read, pausing between them.
     *
     * Battle history is read for every round by default. Pass `$historySince` to read
     * only the rounds whose battles started after that moment (often none), or
     * `$readHistory: false` to skip it, which keeps the login short.
     *
     * @param  (Closure(string, array<string, int|string>): void)|null  $onRead  called before each read
     * @return array{
     *     zone: string,
     *     game_uid: string,
     *     game_season_id: int|null,
     *     round: int|null,
     *     server_ids: list<int>,
     *     reads: list<array{command: string, params: array<string, int|string>, reply: array<string, mixed>|null, error: string|null}>,
     * }
     *
     * @throws GameClientException when the login fails or the server ends the session.
     */
    public function snapshot(
        GameAccount $account,
        float $pauseSeconds = 3.0,
        ?Closure $onRead = null,
        bool $readHistory = true,
        ?DateTimeInterface $historySince = null,
    ): array {
        $session = $this->client->connect($account);
        $reads = [];

        $read = function (string $command, array $params = []) use ($session, &$reads, $pauseSeconds, $onRead): ?SfsObject {
            if ($reads !== []) {
                $this->pause($session, $pauseSeconds);
            }

            if ($onRead !== null) {
                $onRead($command, $params);
            }

            try {
                $reply = $this->client->command($session, $command, self::params($params));
                $reads[] = ['command' => $command, 'params' => $params, 'reply' => $reply->toArray(), 'error' => null];

                return $reply;
            } catch (SessionEndedException $e) {
                throw $e;
            } catch (GameClientException $e) {
                $reads[] = ['command' => $command, 'params' => $params, 'reply' => null, 'error' => $e->getMessage()];

                return null;
            }
        };

        try {
            $serverIds = self::serverIds($read('rq.server.camp.info'));

            if ($serverIds === []) {
                $serverIds = [(int) GameClient::serverIdFromZone($session->zone)];
            }

            $activity = $read('lw.camp.declare.war.act.info')?->getObject('actObj');
            $round = $activity?->getInt('round') ?: null;

            foreach (array_keys(config('season.factions')) as $campId) {
                $read('lw.camp.declare.war.camp.info', ['campId' => $campId]);
            }

            foreach (config('season.rankings') as $rankType) {
                $read('lw.season.rank.info', ['rank_type' => $rankType, 'pageSize' => 100]);
            }

            $historyRounds = match (true) {
                ! $readHistory => [],
                $historySince !== null => self::roundsStartedBetween($activity, $historySince, now()),
                $round !== null => range(1, $round),
                default => [],
            };

            foreach ($historyRounds as $pastRound) {
                $read('lw.camp.battle.history', ['type' => self::ALL_BATTLES, 'round' => $pastRound]);
            }
        } finally {
            $session->close();
        }

        return [
            'zone' => $session->zone,
            'game_uid' => $session->gameUid,
            'game_season_id' => $session->seasonId,
            'round' => $round,
            'server_ids' => $serverIds,
            'reads' => $reads,
        ];
    }

    /**
     * The warzones taking part in the season, from the faction info's `campInfo` entries.
     *
     * @return list<int>
     */
    public static function serverIds(?SfsObject $factionInfo): array
    {
        $campInfo = $factionInfo?->get('campInfo');
        $entries = match (true) {
            $campInfo instanceof SfsArray => $campInfo->objects(),
            $campInfo instanceof SfsObject => array_values(array_filter(array_map($campInfo->getObject(...), $campInfo->keys()))),
            default => [],
        };

        $ids = array_map(fn (SfsObject $entry): int => $entry->getInt('serverId'), $entries);

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Rounds whose battles started after `$since` and by `$until`. A round's battle
     * starts at its `declareTime`.
     *
     * @return list<int>
     */
    public static function roundsStartedBetween(?SfsObject $activity, DateTimeInterface $since, DateTimeInterface $until): array
    {
        $rounds = [];

        foreach ($activity?->getArray('timeInfos')?->objects() ?? [] as $time) {
            $startsAt = intdiv($time->getInt('declareTime'), 1000);

            if ($startsAt > $since->getTimestamp() && $startsAt <= $until->getTimestamp()) {
                $rounds[] = $time->getInt('round');
            }
        }

        return $rounds;
    }

    /**
     * Wait between reads while keeping the connection alive and draining server pushes.
     */
    private function pause(GameSession $session, float $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        do {
            $session->connection->nextEnvelope(max(0.0, min(1.0, $deadline - microtime(true))));
        } while (microtime(true) < $deadline);
    }

    /**
     * Build command params: ints go as Int and everything else as a UTF string, as the client sends them.
     *
     * @param  array<string, int|string>  $params
     */
    private static function params(array $params): SfsObject
    {
        $object = new SfsObject;

        foreach ($params as $key => $value) {
            is_int($value) ? $object->putInt($key, $value) : $object->putUtfString($key, $value);
        }

        return $object;
    }
}
