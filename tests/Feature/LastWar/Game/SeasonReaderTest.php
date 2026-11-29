<?php

use App\LastWar\Game\Exceptions\CommandFailedException;
use App\LastWar\Game\Exceptions\SessionEndedException;
use App\LastWar\Game\GameClient;
use App\LastWar\Game\SeasonReader;
use App\LastWar\Game\Sfs\SfsArray;
use App\LastWar\Game\Sfs\SfsObject;
use App\Models\GameAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Tests\Support\FakeGameTransport;
use Tests\Support\GameFixtures;

/**
 * A `rq.server.camp.info` reply listing each warzone's faction.
 *
 * @param  array<int, int>  $campByServer
 */
function factionInfoReply(array $campByServer): SfsObject
{
    $campInfo = new SfsArray;

    foreach ($campByServer as $serverId => $campId) {
        $campInfo->addObject((new SfsObject)->putInt('serverId', $serverId)->putInt('campId', $campId)->putInt('showSelect', 1));
    }

    return (new SfsObject)->putArray('campInfo', $campInfo);
}

/**
 * Fake the game client: one login, with replies looked up by command name.
 *
 * @param  array<string, SfsObject|Throwable>  $replies
 * @param  list<array{string, array<string, mixed>}>  $sent  collects each command and its params
 */
function fakeSeasonGame(array $replies, array &$sent): void
{
    test()->mock(GameClient::class, function (MockInterface $client) use ($replies, &$sent) {
        $client->shouldReceive('connect')->once()->andReturn(GameFixtures::session(new FakeGameTransport));
        $client->shouldReceive('command')->andReturnUsing(function ($session, string $command, SfsObject $params) use ($replies, &$sent) {
            $sent[] = [$command, $params->toArray(), array_map(fn (string $key): string => $params->value($key)->type->name, $params->keys())];
            $reply = $replies[$command] ?? new SfsObject;

            if ($reply instanceof Throwable) {
                throw $reply;
            }

            return $reply;
        });
    });
}

beforeEach(function () {
    $this->account = GameAccount::factory()->create();
});

it('runs every season read in one login', function () {
    $sent = [];

    fakeSeasonGame([
        'rq.server.camp.info' => factionInfoReply([783 => 1, 790 => 2]),
        'lw.camp.declare.war.act.info' => (new SfsObject)->putObject('actObj', (new SfsObject)->putInt('round', 2)),
        'lw.camp.declare.war.camp.info' => (new SfsObject)->putArray('list', (new SfsArray)->addObject((new SfsObject)
            ->putUtfString('allianceId', 'abc')
            ->putLong('resourceNum', 12_000))),
    ], $sent);

    $snapshot = app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0);

    expect(array_map(fn (array $read): array => [$read[0], $read[1]], $sent))->toBe([
        ['rq.server.camp.info', []],
        ['lw.camp.declare.war.act.info', []],
        ['lw.camp.declare.war.camp.info', ['campId' => 1]],
        ['lw.camp.declare.war.camp.info', ['campId' => 2]],
        ['lw.season.rank.info', ['rank_type' => 7, 'pageSize' => 100]],
        ['lw.season.rank.info', ['rank_type' => 8, 'pageSize' => 100]],
        ['lw.camp.battle.history', ['type' => 0, 'round' => 1]],
        ['lw.camp.battle.history', ['type' => 0, 'round' => 2]],
    ])
        ->and(collect($sent)->pluck(2)->flatten()->unique()->values()->all())->toBe(['Int'])
        ->and($snapshot['round'])->toBe(2)
        ->and($snapshot['server_ids'])->toBe([783, 790])
        ->and($snapshot['reads'][2]['reply'])->toBe(['list' => [['allianceId' => 'abc', 'resourceNum' => 12_000]]]);
});

it('records a failed read and carries on', function () {
    $sent = [];

    fakeSeasonGame([
        'rq.server.camp.info' => factionInfoReply([783 => 1]),
        'lw.season.rank.info' => new CommandFailedException('lw.season.rank.info', '120001'),
    ], $sent);

    $snapshot = app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0);
    $errors = array_column($snapshot['reads'], 'error', 'command');

    expect($errors['lw.season.rank.info'])->toContain('120001')
        ->and($errors['lw.camp.declare.war.camp.info'])->toBeNull();
});

it('falls back to its own warzone and skips the history when no round is known', function () {
    $sent = [];

    fakeSeasonGame([], $sent);

    $snapshot = app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0);

    expect($snapshot['server_ids'])->toBe([783])
        ->and($snapshot['round'])->toBeNull()
        ->and(array_column($sent, 0))->not->toContain('lw.camp.battle.history');
});

it('stops when the server ends the session', function () {
    $sent = [];

    fakeSeasonGame(['lw.camp.declare.war.act.info' => new SessionEndedException('push.user.off')], $sent);

    expect(fn () => app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0))
        ->toThrow(SessionEndedException::class);

    expect(array_column($sent, 0))->toBe(['rq.server.camp.info', 'lw.camp.declare.war.act.info']);
});

it('reads campInfo keyed by server as well as listed', function () {
    $keyed = (new SfsObject)->putObject('campInfo', (new SfsObject)
        ->putObject('783', (new SfsObject)->putInt('serverId', 783))
        ->putObject('790', (new SfsObject)->putInt('serverId', 790)));

    expect(SeasonReader::serverIds($keyed))->toBe([783, 790])
        ->and(SeasonReader::serverIds(null))->toBe([]);
});

it('saves the snapshot from the command', function () {
    $sent = [];
    $path = storage_path('framework/testing/season-snapshot.json');

    fakeSeasonGame(['rq.server.camp.info' => factionInfoReply([783 => 1])], $sent);

    $this->artisan('lastwar:game-season', ['team' => $this->account->team->slug, '--pause' => 0, '--output' => $path])
        ->expectsOutputToContain('Reading lw.camp.declare.war.camp.info {"campId":2}')
        ->expectsOutputToContain('Saved 6 reads (0 failed) for season unknown round unknown across warzones [783]')
        ->assertSuccessful();

    $saved = json_decode(File::get($path), true);
    File::delete($path);

    expect($saved['reads'])->toHaveCount(6)
        ->and($saved['zone'])->toBe('APS783')
        ->and($saved)->toHaveKey('taken_at');
});

it('skips the battle history when asked to', function () {
    $sent = [];

    fakeSeasonGame([
        'rq.server.camp.info' => factionInfoReply([783 => 1]),
        'lw.camp.declare.war.act.info' => (new SfsObject)->putObject('actObj', (new SfsObject)->putInt('round', 3)),
    ], $sent);

    app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0, readHistory: false);

    expect(array_column($sent, 0))->not->toContain('lw.camp.battle.history');
});

it('reads only the rounds fought since a given moment', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
    $sent = [];
    $times = new SfsArray;

    foreach ([6 => '2026-11-21 14:30', 7 => '2026-11-25 14:30', 8 => '2026-11-28 14:30'] as $round => $at) {
        $times->addObject((new SfsObject)->putInt('round', $round)->putLong('declareTime', CarbonImmutable::parse($at, 'UTC')->getTimestampMs()));
    }

    fakeSeasonGame([
        'rq.server.camp.info' => factionInfoReply([783 => 1]),
        'lw.camp.declare.war.act.info' => (new SfsObject)->putObject('actObj', (new SfsObject)->putInt('round', 7)->putArray('timeInfos', $times)),
    ], $sent);

    app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0, historySince: CarbonImmutable::parse('2026-11-24 18:00', 'UTC'));

    expect(collect($sent)->where(0, 'lw.camp.battle.history')->pluck(1)->all())->toBe([['type' => 0, 'round' => 7]]);
});

it('passes on the season the gate server reported', function () {
    $this->mock(GameClient::class, function (MockInterface $client) {
        $client->shouldReceive('connect')->once()->andReturn(GameFixtures::session(new FakeGameTransport)->withSeasonId(3));
        $client->shouldReceive('command')->andReturn(new SfsObject);
    });

    expect(app(SeasonReader::class)->snapshot($this->account, pauseSeconds: 0)['game_season_id'])->toBe(3);
});
