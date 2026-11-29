<?php

use App\LastWar\Season\SeasonAlliance;
use App\LastWar\Season\SeasonRules;
use App\LastWar\Season\SeasonStandingsBuilder;
use App\Models\Season;
use App\Models\SeasonSnapshot;
use Carbon\CarbonImmutable;
use Database\Factories\SeasonSnapshotFactory;

function read(string $command, array $params, ?array $reply): array
{
    return ['command' => $command, 'params' => $params, 'reply' => $reply, 'error' => $reply === null ? 'failed' : null];
}

/**
 * A snapshot with RACS and one unlisted alliance in faction 1 and HmH in faction 2.
 */
function seasonReads(array $extra = [], array $activity = []): array
{
    return [
        'round' => 7,
        'server_ids' => [1919, 1903],
        'reads' => [
            read('lw.camp.declare.war.act.info', [], ['campId' => 1, 'actObj' => ['round' => 7, 'isEnd' => false, ...$activity]]),
            read('lw.camp.declare.war.camp.info', ['campId' => 1], ['list' => [
                ['allianceId' => 'racs', 'abbr' => 'RACS', 'name' => 'Supreme Resistance', 'rank' => 1, 'serverId' => 1919, 'power' => 17_000_000_000, 'resourceNum' => 5_000_000, 'canRobNum' => 1_000_000],
            ]]),
            read('lw.camp.declare.war.camp.info', ['campId' => 2], ['list' => [
                ['allianceId' => 'hmh', 'abbr' => 'HmH', 'name' => 'Hades Makes History', 'rank' => 1, 'serverId' => 1903, 'power' => 19_000_000_000, 'resourceNum' => 4_000_000, 'canRobNum' => 600_000],
            ]]),
            read('lw.season.rank.info', ['rank_type' => 7, 'pageSize' => 100], ['rank' => [
                ['allianceId' => 'racs', 'abbr' => 'RACS', 'name' => 'Supreme Resistance', 'score' => '6000000', 'rank' => 1, 'serverId' => 1919],
                ['allianceId' => 'late', 'abbr' => 'LATE', 'name' => 'Latecomers', 'score' => '100000', 'rank' => 2, 'serverId' => 1919],
            ]]),
            read('lw.season.rank.info', ['rank_type' => 8, 'pageSize' => 100], ['rank' => [
                ['allianceId' => 'hmh', 'abbr' => 'HmH', 'name' => 'Hades Makes History', 'score' => '4500000', 'rank' => 1, 'serverId' => 1903],
            ]]),
            ...$extra,
        ],
    ];
}

function battleAt(string $at): array
{
    return ['timeInfos' => [['round' => 7, 'declareTime' => CarbonImmutable::parse($at, 'UTC')->getTimestampMs()]]];
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
    $this->season = Season::factory()->create(['faction_names' => [1 => 'Reds', 2 => 'Golds']]);
});

it('builds each alliance standing from the season reads', function () {
    $standings = app(SeasonStandingsBuilder::class)->build(seasonReads(), now(), $this->season, ourAllianceId: 'racs');
    $alliances = collect($standings['alliances'])->keyBy('alliance_id');

    expect($standings['our_faction'])->toBe(1)
        ->and($standings['factions'])->toBe([1 => 'Reds', 2 => 'Golds'])
        ->and($alliances['racs'])->toMatchArray([
            'faction' => 1,
            'matchup_rank' => 1,
            'spice' => 6_000_000,
            'spice_at_reset' => 5_000_000,
            'ancillaries' => 2,
            'production_rate' => null,
            'production_measured' => false,
        ])
        ->and($alliances['late'])->toMatchArray(['matchup_rank' => 2, 'ancillaries' => null, 'spice' => 100_000])
        ->and($alliances['hmh'])->toMatchArray(['faction' => 2, 'ancillaries' => 1]);
});

it('counts ancillaries with the season loss rules', function () {
    $season = Season::factory()->create(['loss_main' => 0.08, 'loss_ancillary' => 0.03, 'max_ancillaries' => 4]);

    // RACS can lose 1,000,000 of 5,000,000: 20% is 8% plus four 3% ancillaries.
    $standings = app(SeasonStandingsBuilder::class)->build(seasonReads(), now(), $season);

    expect(collect($standings['alliances'])->firstWhere('alliance_id', 'racs')['ancillaries'])->toBe(4);
});

it('returns nothing when no season is running', function () {
    $snapshot = ['round' => null, 'server_ids' => [1919], 'reads' => [
        read('lw.camp.declare.war.act.info', [], null),
        read('lw.camp.declare.war.camp.info', ['campId' => 1], ['list' => []]),
        read('lw.season.rank.info', ['rank_type' => 7, 'pageSize' => 100], null),
    ]];

    expect(app(SeasonStandingsBuilder::class)->build($snapshot, now(), $this->season))->toBeNull();
});

it('measures production less battle loot since the previous refresh', function () {
    $previous = SeasonSnapshot::factory()->for($this->season)->create([
        'team_id' => $this->season->team_id,
        'taken_at' => now()->subHours(24),
        'alliances' => [
            SeasonSnapshotFactory::alliance(['alliance_id' => 'racs', 'spice' => 5_900_000]),
            SeasonSnapshotFactory::alliance(['alliance_id' => 'hmh', 'faction' => 2, 'spice' => 4_000_000]),
        ],
    ]);

    $history = read('lw.camp.battle.history', ['type' => 0, 'round' => 7], ['list' => [
        ['alResChangeInfo' => ['hmh' => 400_000, 'racs' => -400_000]],
    ]]);

    $standings = app(SeasonStandingsBuilder::class)->build(seasonReads([$history], battleAt('2026-11-25 14:30')), now(), $this->season, $previous);
    $alliances = collect($standings['alliances'])->keyBy('alliance_id');

    expect($alliances['racs'])->toMatchArray(['production_rate' => (int) round((100_000 + 400_000) / 24), 'production_measured' => true])
        ->and($alliances['hmh'])->toMatchArray(['production_rate' => (int) round((500_000 - 400_000) / 24), 'production_measured' => true])
        ->and($alliances['late']['production_rate'])->toBeNull()
        ->and($standings['observed_since'])->toBe($previous->taken_at->toIso8601String());
});

it('carries the last measured rate forward while a battle may still be running', function () {
    $previous = SeasonSnapshot::factory()->for($this->season)->create([
        'team_id' => $this->season->team_id,
        'taken_at' => now()->subHours(24),
        'alliances' => [SeasonSnapshotFactory::alliance(['alliance_id' => 'racs', 'spice' => 5_000_000, 'production_rate' => 5_800])],
    ]);
    $history = read('lw.camp.battle.history', ['type' => 0, 'round' => 7], ['list' => []]);

    $standings = app(SeasonStandingsBuilder::class)->build(seasonReads([$history], battleAt(now()->subMinutes(20)->toDateTimeString())), now(), $this->season, $previous);
    $alliances = collect($standings['alliances'])->keyBy('alliance_id');

    expect($alliances['racs'])->toMatchArray(['production_rate' => 5_800, 'production_measured' => false])
        ->and($alliances['hmh']['production_rate'])->toBeNull()
        ->and($standings['observed_since'])->toBeNull();
});

it('does not measure production from refreshes too close together', function () {
    $previous = SeasonSnapshot::factory()->for($this->season)->create([
        'team_id' => $this->season->team_id,
        'taken_at' => now()->subMinutes(10),
        'alliances' => [SeasonSnapshotFactory::alliance(['alliance_id' => 'racs', 'spice' => 5_999_000, 'production_rate' => 5_800])],
    ]);

    $standings = app(SeasonStandingsBuilder::class)->build(seasonReads(), now(), $this->season, $previous);

    expect(collect($standings['alliances'])->firstWhere('alliance_id', 'racs'))->toMatchArray(['production_rate' => 5_800, 'production_measured' => false]);
});

it('breaks down the spice at risk for every building combination', function () {
    $alliance = SeasonAlliance::fromArray(SeasonSnapshotFactory::alliance(['spice' => 6_000_000, 'ancillaries' => 2]), SeasonRules::defaults());

    expect($alliance->fullWipeLoss())->toBe(1_200_000)
        ->and(array_map(fn (array $row): array => [$row['main'], $row['ancillaries'], $row['loss']], $alliance->lossBreakdown()))->toBe([
            [false, 0, 0], [false, 1, 300_000], [false, 2, 600_000],
            [true, 0, 600_000], [true, 1, 900_000], [true, 2, 1_200_000],
        ])
        ->and(SeasonAlliance::fromArray(SeasonSnapshotFactory::alliance(['spice' => 1_000_000, 'ancillaries' => null]), new SeasonRules(0.1, 0.05, 2))->fullWipeLoss())->toBe(200_000);
});
