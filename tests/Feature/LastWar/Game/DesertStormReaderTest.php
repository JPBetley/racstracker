<?php

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\LastWar\Game\DesertStormReader;
use App\LastWar\Game\Envelope;
use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\GameClient;
use App\LastWar\Game\Sfs\SfsArray;
use App\LastWar\Game\Sfs\SfsObject;
use App\Models\GameAccount;
use Carbon\CarbonImmutable;
use Mockery\MockInterface;
use Tests\Support\FakeGameTransport;
use Tests\Support\GameFixtures;

/**
 * A Desert Storm player row, as `dragon.*` replies carry it.
 */
function dragonPlayer(string $uid, int $group, int $state, int $heroPower, int $score = 0): SfsObject
{
    return (new SfsObject)
        ->putUtfString('uid', $uid)
        ->putUtfString('name', " Player {$uid} ")
        ->putInt('group', $group)
        ->putInt('state', $state)
        ->putLong('heroPower', $heroPower)
        ->putLong('power', $heroPower * 3)
        ->putLong('armyPower', $heroPower * 2)
        ->putLong('score', $score);
}

function dragonArray(SfsObject ...$objects): SfsArray
{
    $array = new SfsArray;

    foreach ($objects as $object) {
        $array->addObject($object);
    }

    return $array;
}

it('reads the starters and subs of both squads', function () {
    $session = GameFixtures::session(new FakeGameTransport);

    $this->mock(GameClient::class, function (MockInterface $client) use ($session) {
        $client->shouldReceive('command')->once()
            ->withArgs(fn ($given, $command) => $given === $session && $command === 'dragon.assign.player.info')
            ->andReturn((new SfsObject)->putArray('users', dragonArray(
                dragonPlayer('1001', 1, 1, 50_000_000),
                dragonPlayer('1002', 1, 2, 40_000_000),
                dragonPlayer('1003', 2, 1, 30_000_000),
                dragonPlayer('1004', 1, 0, 20_000_000),
                dragonPlayer('1005', 0, 0, 10_000_000),
            )));
    });

    $registrants = app(DesertStormReader::class)->registrants($session);

    expect($registrants)->toHaveCount(3)
        ->and($registrants[0])->toBe([
            'uid' => '1001',
            'name' => 'Player 1001',
            'hero_power' => 50_000_000,
            'power' => 150_000_000,
            'army_power' => 100_000_000,
            'squad' => DesertStormSquad::A,
            'role' => DesertStormRole::Starter,
        ])
        ->and($registrants[1]['role'])->toBe(DesertStormRole::Sub)
        ->and($registrants[2]['squad'])->toBe(DesertStormSquad::B);
});

it('throws when the assignment reply has no users list', function () {
    $this->mock(GameClient::class, function (MockInterface $client) {
        $client->shouldReceive('command')->andReturn(new SfsObject);
    });

    expect(fn () => app(DesertStormReader::class)->registrants(GameFixtures::session(new FakeGameTransport)))
        ->toThrow(GameClientException::class, 'no users list');
});

/**
 * A `dragon.battle.history` entry.
 */
function dragonHistory(string $allianceId, int $group, string $endedAtUtc, int $score, int $players): SfsObject
{
    return (new SfsObject)
        ->putUtfString('allianceId', $allianceId)
        ->putInt('groupM', $group)
        ->putLong('battleTime', CarbonImmutable::parse($endedAtUtc, 'UTC')->getTimestampMs())
        ->putInt('score', $score)
        ->putInt('userNum', $players);
}

/**
 * A result mail as `push.chat.get.system.mails` carries it, contents double-encoded.
 */
function resultMail(string $allianceId, int $score, array $ranks): SfsObject
{
    $contents = ['b' => ['mailId' => 23003], 'obj' => [
        'result' => 1,
        'alliances' => [
            ['alId' => $allianceId, 'score' => $score, 'abbr' => 'RACS'],
            ['alId' => 'theirs', 'score' => 1, 'abbr' => 'THEM'],
        ],
        'ranks' => array_map(fn (array $rank) => ['uid' => $rank[0], 'name' => " {$rank[0]} ", 'score' => $rank[1], 'rank' => 1], $ranks),
    ]];

    return (new SfsObject)
        ->putInt('type', 109)
        ->putUtfString('uid', bin2hex(random_bytes(8)))
        ->putLong('createTime', 1)
        ->putUtfString('contentsLocal', json_encode(json_encode($contents)));
}

function mailPage(array $mails, bool $more, string $lastUid = 'cursor', int $lastTime = 99): Envelope
{
    return FakeGameTransport::extension('push.chat.get.system.mails', (new SfsObject)
        ->putArray('msg', dragonArray(...$mails))
        ->putBool('more', $more)
        ->putUtfString('lastUid', $lastUid)
        ->putLong('lastMailTime', $lastTime));
}

it('finds the alliance\'s matches that ended on a friday by server time', function () {
    $session = GameFixtures::session(new FakeGameTransport);

    $this->mock(GameClient::class, function (MockInterface $client) {
        $client->shouldReceive('command')->once()
            ->withArgs(fn ($session, $command) => $command === 'dragon.battle.history')
            ->andReturn((new SfsObject)->putArray('historyArr', dragonArray(
                dragonHistory('ours', 2, '2026-11-27 20:30:00', 183_064, 22),
                // The late slot ends after midnight UTC, still Friday on the server's clock.
                dragonHistory('ours', 1, '2026-11-28 01:30:00', 339_965, 23),
                dragonHistory('ours', 1, '2026-11-21 01:30:00', 277_375, 26),
            )));
    });

    expect(app(DesertStormReader::class)->matchesOn($session, 'ours', CarbonImmutable::parse('2026-11-27')))->toBe([
        'b' => ['score' => 183_064, 'players' => 22],
        'a' => ['score' => 339_965, 'players' => 23],
    ]);
});

it('pages through the mailbox for result mails', function () {
    $transport = (new FakeGameTransport)->script([
        FakeGameTransport::extension('chat.get.system.mails', (new SfsObject)->putBool('success', true)),
        mailPage([resultMail('ours', 10, [['1001', 5]]), (new SfsObject)->putInt('type', 2)], more: true, lastUid: 'page-1', lastTime: 1234),
        mailPage([resultMail('ours', 20, [['1002', 6]])], more: false),
    ]);
    $transport->connect('game', 1, 1.0);

    $mails = app(DesertStormReader::class)->resultMails(GameFixtures::session($transport));

    expect($mails)->toHaveCount(2)
        ->and($mails[1]['ranks'][0]['uid'])->toBe('1002');

    $requests = array_values(array_filter($transport->sent, fn ($e) => $e->command() === 'chat.get.system.mails'));

    expect($requests)->toHaveCount(2)
        ->and($requests[0]->params()->getString('firstCmd'))->toBe('YES')
        ->and($requests[0]->params()->getString('clientseq'))->toBe('0')
        ->and($requests[1]->params()->getString('clientseq'))->toBe('page-1')
        ->and($requests[1]->params()->getInt('time'))->toBe(1234);
});

it('ties each squad to the result mail carrying its final score', function () {
    $transport = (new FakeGameTransport)->script([
        mailPage([
            resultMail('ours', 183_064, [['2001', 900], ['2002', 0]]),
            resultMail('ours', 339_965, [['1001', 5_000]]),
        ], more: false),
    ]);
    $transport->connect('game', 1, 1.0);
    $session = GameFixtures::session($transport);

    $this->mock(GameClient::class, function (MockInterface $client) use ($session) {
        $client->shouldReceive('connect')->once()->andReturn($session);
        $client->shouldReceive('command')
            ->withArgs(fn ($given, $command) => $command === 'dragon.battle.history')
            ->andReturn((new SfsObject)->putArray('historyArr', dragonArray(
                dragonHistory('ours', 2, '2026-11-27 20:30:00', 183_064, 2),
                dragonHistory('ours', 1, '2026-11-28 01:30:00', 339_965, 1),
            )));
        $client->shouldReceive('command')
            ->withArgs(fn ($given, $command) => $command === 'al.rank')
            ->andReturn((new SfsObject)->putUtfString('allianceId', 'ours')->putArray('list', new SfsArray));
    });

    $read = app(DesertStormReader::class)->readResults(GameAccount::factory()->make(), 'ours', CarbonImmutable::parse('2026-11-27'));

    expect($read['results'])->toBe([
        'a' => [['uid' => '1001', 'name' => '1001', 'score' => 5_000]],
        'b' => [['uid' => '2001', 'name' => '2001', 'score' => 900], ['uid' => '2002', 'name' => '2002', 'score' => 0]],
    ])->and($read['expected'])->toEqual(['a' => 1, 'b' => 2]);
});

it('reports no results for a squad that did not play that friday', function () {
    $session = GameFixtures::session(new FakeGameTransport);

    $this->mock(GameClient::class, function (MockInterface $client) use ($session) {
        $client->shouldReceive('connect')->andReturn($session);
        $client->shouldReceive('command')
            ->withArgs(fn ($given, $command) => $command === 'dragon.battle.history')
            ->andReturn((new SfsObject)->putArray('historyArr', new SfsArray));
        $client->shouldReceive('command')
            ->withArgs(fn ($given, $command) => $command === 'al.rank')
            ->andReturn((new SfsObject)->putUtfString('allianceId', 'ours')->putArray('list', new SfsArray));
    });

    $read = app(DesertStormReader::class)->readResults(GameAccount::factory()->make(), 'ours', CarbonImmutable::parse('2026-11-27'));

    expect($read['results'])->toBe(['a' => null, 'b' => null]);
});
