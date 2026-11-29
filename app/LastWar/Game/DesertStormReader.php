<?php

namespace App\LastWar\Game;

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\Sfs\SfsArray;
use App\LastWar\Game\Sfs\SfsObject;
use App\Models\DesertStormMatch;
use App\Models\GameAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Reads Desert Storm registrations and match results straight from the game.
 *
 * The game's internal name for Desert Storm is "Dragon": every command lives under
 * `dragon.*`. Squads are the game's groups 1 (Team A) and 2 (Team B). As with
 * AllianceReader, each read logs in once, and logging in kicks the account off any
 * other device.
 *
 * Who played comes from the result mails, matched to squads through the match
 * history. `dragon.battle.score.info` would be more direct, but the server only
 * answers it while a match is running.
 */
class DesertStormReader
{
    /**
     * The mail type of a Desert Storm result, in the client's `MailEnum`.
     */
    private const int RESULT_MAIL = 109;

    private const int MAIL_PAGE_SIZE = 100;

    /**
     * A ceiling on mail pages, well above the ten-day mailbox at 100 mails a page.
     */
    private const int MAX_MAIL_PAGES = 60;

    public function __construct(
        private readonly GameClient $client,
        private readonly AllianceReader $alliance,
    ) {}

    /**
     * Log in once and read the alliance member list and the current registrations.
     *
     * @return array{
     *     members: list<array{uid: string, name: string, rank: int, power: int}>,
     *     registrants: list<array{uid: string, name: string, squad: DesertStormSquad, role: DesertStormRole, hero_power: int, power: int, army_power: int}>,
     * }
     *
     * @throws GameClientException
     */
    public function readRegistrants(GameAccount $account, string $allianceId): array
    {
        $session = $this->client->connect($account);

        try {
            return [
                'members' => $this->alliance->members($session, $allianceId),
                'registrants' => $this->registrants($session),
            ];
        } finally {
            $session->close();
        }
    }

    /**
     * Log in once and read the alliance member list and both squads' results for a Friday.
     *
     * A squad with no result mail for that Friday maps to null, which the caller should
     * treat as "no results yet" rather than "nobody played".
     *
     * @return array{
     *     members: list<array{uid: string, name: string, rank: int, power: int}>,
     *     results: array<string, list<array{uid: string, name: string, score: int}>|null>,
     *     expected: array<string, int>,
     * }
     *
     * @throws GameClientException
     */
    public function readResults(GameAccount $account, string $allianceId, CarbonInterface $matchOn): array
    {
        $session = $this->client->connect($account);

        try {
            $matches = $this->matchesOn($session, $allianceId, $matchOn);
            $mails = $matches === [] ? [] : $this->resultMails($session);

            $results = [];
            $expected = [];

            foreach (DesertStormSquad::cases() as $squad) {
                $match = $matches[$squad->value] ?? null;
                $results[$squad->value] = $match === null ? null : self::playersFor($mails, $allianceId, $match['score']);

                if ($match !== null) {
                    $expected[$squad->value] = $match['players'];
                }
            }

            return [
                'members' => $this->alliance->members($session, $allianceId),
                'results' => $results,
                'expected' => $expected,
            ];
        } finally {
            $session->close();
        }
    }

    /**
     * Fetch everyone placed in either squad from the Desert Storm assignment screen.
     *
     * `dragon.assign.player.info` lists the alliance's registrants with their squad
     * (`group`), placement (`state`: 1 starter, 2 substitute, 0 not placed) and three
     * powers. The DS screen ranks by `heroPower`. Players not placed in a squad are
     * left out.
     *
     * @return list<array{uid: string, name: string, squad: DesertStormSquad, role: DesertStormRole, hero_power: int, power: int, army_power: int}>
     *
     * @throws GameClientException
     */
    public function registrants(GameSession $session): array
    {
        $reply = $this->client->command($session, 'dragon.assign.player.info');
        $users = $reply->getArray('users');

        if ($users === null) {
            throw new GameClientException('The Desert Storm assignment list has no users list.');
        }

        $registrants = [];

        foreach ($users->objects() as $user) {
            $squad = DesertStormSquad::fromGroup($user->getInt('group'));
            $role = DesertStormRole::fromState($user->getInt('state'));

            if ($squad === null || $role === null || $user->getString('uid') === '') {
                continue;
            }

            $registrants[] = [
                ...self::player($user),
                'squad' => $squad,
                'role' => $role,
            ];
        }

        return $registrants;
    }

    /**
     * The alliance's matches that finished on the given Friday, by server time, keyed by squad.
     *
     * `dragon.battle.history` lists every match the alliance has played with its final
     * score and how many players took the field, but not who they were. A match's
     * `battleTime` is when it ended, which for the late slot falls just after midnight
     * UTC yet still on Friday by server time.
     *
     * @return array<string, array{score: int, players: int}>
     *
     * @throws GameClientException
     */
    public function matchesOn(GameSession $session, string $allianceId, CarbonInterface $matchOn): array
    {
        $reply = $this->client->command($session, 'dragon.battle.history');
        $matches = [];

        foreach (self::entries($reply->get('historyArr')) as $entry) {
            $squad = DesertStormSquad::fromGroup($entry->getInt('groupM'));
            $endedOn = DesertStormMatch::serverDate(CarbonImmutable::createFromTimestampMs($entry->getInt('battleTime')));

            if ($squad === null || $entry->getString('allianceId') !== $allianceId || ! $endedOn->isSameDay($matchOn)) {
                continue;
            }

            $matches[$squad->value] = [
                'score' => $entry->getInt('score'),
                'players' => $entry->getInt('userNum'),
            ];
        }

        return $matches;
    }

    /**
     * Every Desert Storm result mail in the account's mailbox, decoded.
     *
     * The game mails each alliance member a result (mail type 109) when a squad's
     * match ends, ranking every player who took the field. Mail is pulled the way the
     * client does on login: `chat.get.system.mails` from the oldest stored mail
     * forward, a page at a time, each page arriving as a separate push. The mailbox
     * only reaches back about ten days, which is plenty for last Friday.
     *
     * @return list<array<string, mixed>>
     *
     * @throws GameClientException
     */
    public function resultMails(GameSession $session): array
    {
        $mails = [];
        $cursor = '0';
        $time = 0;

        for ($page = 0; $page < self::MAX_MAIL_PAGES; $page++) {
            $params = (new SfsObject)
                ->putUtfString('clientseq', $cursor)
                ->putLong('time', $time)
                ->putInt('count', self::MAIL_PAGE_SIZE);

            if ($page === 0) {
                $params->putUtfString('firstCmd', 'YES');
            }

            $session->connection->sendExtension('chat.get.system.mails', $params);
            $reply = $session->connection->waitForCommand(['push.chat.get.system.mails'], 30.0);
            $messages = $reply->getArray('msg')?->objects() ?? [];

            foreach ($messages as $message) {
                if ($message->getInt('type') !== self::RESULT_MAIL) {
                    continue;
                }

                $contents = self::decodeJson($message->getString('contentsLocal')) ?? self::decodeJson($message->getString('contents'));

                if (is_array($contents['obj'] ?? null)) {
                    $mails[] = $contents['obj'];
                }
            }

            if ($messages === [] || ! $reply->get('more')) {
                break;
            }

            $cursor = $reply->getString('lastUid');
            $time = $reply->getInt('lastMailTime');
        }

        return $mails;
    }

    /**
     * The players ranked in the result mail whose score for the alliance matches a match's.
     *
     * Result mails do not say which squad they are for, but the alliance's score in the
     * mail is the match's final score, so it ties each mail to one history entry.
     *
     * @param  list<array<string, mixed>>  $mails
     * @return list<array{uid: string, name: string, score: int}>|null
     */
    private static function playersFor(array $mails, string $allianceId, int $score): ?array
    {
        foreach ($mails as $mail) {
            $ours = collect($mail['alliances'] ?? [])->firstWhere('alId', $allianceId);

            if ($ours === null || (int) ($ours['score'] ?? -1) !== $score) {
                continue;
            }

            return collect($mail['ranks'] ?? [])
                ->filter(fn ($rank): bool => is_array($rank) && filled($rank['uid'] ?? null))
                ->map(fn (array $rank): array => [
                    'uid' => (string) $rank['uid'],
                    'name' => trim((string) ($rank['name'] ?? '')),
                    'score' => (int) ($rank['score'] ?? 0),
                ])
                ->values()
                ->all();
        }

        return null;
    }

    /**
     * Decode mail contents, which the server double-encodes as a JSON string inside JSON.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeJson(string $json): ?array
    {
        $value = $json;

        for ($depth = 0; is_string($value) && $depth < 3; $depth++) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }

    /**
     * The fields every Desert Storm player row carries.
     *
     * @return array{uid: string, name: string, hero_power: int, power: int, army_power: int}
     */
    private static function player(SfsObject $user): array
    {
        return [
            'uid' => $user->getString('uid'),
            'name' => trim($user->getString('name')),
            'hero_power' => $user->getInt('heroPower'),
            'power' => $user->getInt('power'),
            'army_power' => $user->getInt('armyPower'),
        ];
    }

    /**
     * The objects inside a collection the client walks with `pairs`, which the
     * server may send as either an array or an object keyed by id.
     *
     * @return list<SfsObject>
     */
    private static function entries(mixed $value): array
    {
        $items = match (true) {
            $value instanceof SfsArray => $value->objects(),
            $value instanceof SfsObject => array_map(fn (string $key): mixed => $value->get($key), $value->keys()),
            default => [],
        };

        return array_values(array_filter($items, fn (mixed $item): bool => $item instanceof SfsObject));
    }
}
