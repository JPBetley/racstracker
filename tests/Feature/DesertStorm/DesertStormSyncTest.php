<?php

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\Enums\ImportType;
use App\Enums\TeamRole;
use App\Jobs\Imports\FetchDesertStormRegistrants;
use App\Jobs\Imports\FetchDesertStormResults;
use App\LastWar\Game\DesertStormReader;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\GameAccount;
use App\Models\Import;
use App\Models\Member;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

const DS_ALLIANCE = 'bd07f5a7e1f547ebbd94ba24b6c3f3d3';

function dsSyncTeam(array $attributes = []): Team
{
    $team = Team::factory()->create(['alliance_id' => DS_ALLIANCE, ...$attributes]);
    $team->members()->attach(User::factory()->create(), ['role' => TeamRole::Owner->value]);
    GameAccount::factory()->for($team)->create();

    return $team;
}

function dsRegistrant(string $uid, DesertStormSquad $squad, DesertStormRole $role, int $heroPower): array
{
    return ['uid' => $uid, 'name' => "Player {$uid}", 'squad' => $squad, 'role' => $role, 'hero_power' => $heroPower, 'power' => $heroPower * 3, 'army_power' => $heroPower * 2];
}

function dsPlayer(string $uid, int $score): array
{
    return ['uid' => $uid, 'name' => "Player {$uid}", 'score' => $score];
}

describe('match dates', function () {
    it('targets the coming friday for registrants and the last finished friday for results', function (string $moment, string $upcoming, string $latest) {
        $at = CarbonImmutable::parse($moment, 'UTC');

        expect(DesertStormMatch::upcomingMatchDate($at)->toDateString())->toBe($upcoming)
            ->and(DesertStormMatch::latestPlayedMatchDate($at)->toDateString())->toBe($latest);
    })->with([
        'thursday 08:00 utc sync' => ['2026-12-03 08:00:00', '2026-12-04', '2026-11-27'],
        'saturday 06:00 utc sync' => ['2026-11-28 06:00:00', '2026-12-04', '2026-11-27'],
        'friday night before the server day ends' => ['2026-11-28 01:30:00', '2026-11-27', '2026-11-20'],
    ]);
});

describe('scheduled commands', function () {
    it('queues a registrant import for each team with a bound account', function () {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC'));

        $team = dsSyncTeam();
        Team::factory()->create(['alliance_id' => str_repeat('b', 32)]);

        $this->artisan('import:desert-storm-registrants')
            ->expectsOutputToContain('Queued 1 Desert Storm registrant import(s) for the match of 2026-12-04.')
            ->assertSuccessful();

        $import = Import::sole();

        expect($import->team_id)->toBe($team->id)
            ->and($import->type)->toBe(ImportType::DesertStormRegistrants)
            ->and($import->payload)->toBe(['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-12-04']);

        Queue::assertPushed(FetchDesertStormRegistrants::class);
    });

    it('skips the results retry for a team whose squads both have results', function () {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-29 06:00:00', 'UTC'));

        $done = dsSyncTeam(['slug' => 'done']);
        DesertStormMatch::factory()->for($done)->on('2026-11-27')->withResults()->create();
        DesertStormMatch::factory()->for($done)->on('2026-11-27')->squad(DesertStormSquad::B)->withResults()->create();

        $half = dsSyncTeam(['slug' => 'half']);
        DesertStormMatch::factory()->for($half)->on('2026-11-27')->withResults()->create();

        $this->artisan('import:desert-storm-results')
            ->expectsOutputToContain('Skipped team [done]')
            ->expectsOutputToContain('Queued 1 Desert Storm results import(s) for the match of 2026-11-27.')
            ->assertSuccessful();

        expect(Import::sole()->team_id)->toBe($half->id);
        Queue::assertPushed(FetchDesertStormResults::class);
    });

    it('schedules the syncs on fixed utc times', function () {
        $events = collect(app(Schedule::class)->events())->keyBy(fn ($event) => str($event->command)->afterLast(' ')->toString());

        expect($events['import:desert-storm-results']->expression)->toBe('0 6 * * 6,0')
            ->and($events['import:desert-storm-results']->timezone)->toBe('UTC')
            ->and($events['import:desert-storm-registrants']->expression)->toBe('0 8 * * 4')
            ->and($events['import:desert-storm-registrants']->timezone)->toBe('UTC');
    });
});

describe('registrant sync', function () {
    beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC')));

    it('records both squads, links members by uid and seeds the suggested lineup', function () {
        $team = dsSyncTeam();
        $member = Member::factory()->for($team)->create(['uid' => '1001']);

        $this->mock(DesertStormReader::class)
            ->shouldReceive('readRegistrants')->once()
            ->andReturn([
                'members' => [['uid' => '1001', 'name' => $member->name, 'rank' => 5, 'power' => 1]],
                'registrants' => [
                    dsRegistrant('1001', DesertStormSquad::A, DesertStormRole::Starter, 50),
                    dsRegistrant('1002', DesertStormSquad::A, DesertStormRole::Starter, 70),
                    dsRegistrant('1003', DesertStormSquad::A, DesertStormRole::Sub, 90),
                    dsRegistrant('2001', DesertStormSquad::B, DesertStormRole::Starter, 10),
                ],
            ]);

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormRegistrants,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-12-04'],
        ]);

        (new FetchDesertStormRegistrants($import))->handle();

        $a = $team->desertStormMatches()->where('squad', 'a')->sole();

        expect($a->match_on->toDateString())->toBe('2026-12-04')
            ->and($a->registrants_synced_at)->not->toBeNull()
            ->and($a->registrants()->count())->toBe(3)
            ->and($a->registrants()->where('uid', '1001')->value('member_id'))->toBe($member->id)
            ->and($a->slots()->count())->toBe(20)
            ->and($a->slots()->where('position', 1)->first()->registrant->uid)->toBe('1002')
            ->and($a->slots()->where('position', 2)->first()->registrant->uid)->toBe('1001')
            ->and($team->desertStormMatches()->where('squad', 'b')->sole()->registrants()->count())->toBe(1)
            ->and($import->fresh()->results)->toMatchArray([
                'match_on' => '2026-12-04',
                'squads' => ['a' => ['starters' => 2, 'subs' => 1], 'b' => ['starters' => 1, 'subs' => 0]],
                'total' => 4,
            ]);
    });

    it('drops players who unregistered and keeps an edited lineup on a re-sync', function () {
        $team = dsSyncTeam();
        $match = DesertStormMatch::factory()->for($team)->on('2026-12-04')->withRegistrants()->create();
        $stays = DesertStormRegistrant::factory()->for($match, 'match')->create(['uid' => '1001']);
        $leaves = DesertStormRegistrant::factory()->for($match, 'match')->create(['uid' => '1002']);
        $match->slots()->create(['position' => 1, 'name' => 'Oil', 'desert_storm_registrant_id' => $leaves->id]);
        $match->slots()->create(['position' => 2, 'name' => 'Field', 'desert_storm_registrant_id' => $stays->id]);

        $this->mock(DesertStormReader::class)
            ->shouldReceive('readRegistrants')->once()
            ->andReturn([
                'members' => [],
                'registrants' => [dsRegistrant('1001', DesertStormSquad::A, DesertStormRole::Starter, 50)],
            ]);

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormRegistrants,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-12-04'],
        ]);

        (new FetchDesertStormRegistrants($import))->handle();

        $slots = $match->slots()->get()->keyBy('position');

        expect($match->registrants()->pluck('uid')->all())->toBe(['1001'])
            ->and($slots[1]->desert_storm_registrant_id)->toBeNull()
            ->and($slots[2]->desert_storm_registrant_id)->toBe($stays->id)
            ->and($match->slots()->count())->toBe(2)
            ->and($import->fresh()->results['roster_error'])->toContain('no members');
    });

    it('refuses an empty registration list rather than wiping the lineup', function () {
        $team = dsSyncTeam();

        $this->mock(DesertStormReader::class)
            ->shouldReceive('readRegistrants')->once()
            ->andReturn(['members' => [], 'registrants' => []]);

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormRegistrants,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-12-04'],
        ]);

        $job = (new FetchDesertStormRegistrants($import))->withFakeQueueInteractions();
        $job->handle();

        $job->assertFailed();
        expect(DesertStormMatch::count())->toBe(0);
    });

    it('fails when the queued match is no longer the upcoming one', function () {
        $team = dsSyncTeam();
        $this->mock(DesertStormReader::class)->shouldNotReceive('readRegistrants');

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormRegistrants,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-11-27'],
        ]);

        $job = (new FetchDesertStormRegistrants($import))->withFakeQueueInteractions();
        $job->handle();

        $job->assertFailed();
    });
});

describe('results sync', function () {
    beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-28 06:00:00', 'UTC')));

    it('marks who played and who missed, starters and subs alike', function () {
        $team = dsSyncTeam();
        $match = DesertStormMatch::factory()->for($team)->on('2026-11-27')->withRegistrants()->create();
        DesertStormRegistrant::factory()->for($match, 'match')->create(['uid' => '1001']);
        DesertStormRegistrant::factory()->for($match, 'match')->create(['uid' => '1002']);
        DesertStormRegistrant::factory()->for($match, 'match')->sub()->create(['uid' => '1003']);
        DesertStormRegistrant::factory()->for($match, 'match')->sub()->create(['uid' => '1004']);

        $this->mock(DesertStormReader::class)
            ->shouldReceive('readResults')->once()
            ->andReturn([
                'members' => [],
                'results' => [
                    'a' => [dsPlayer('1001', 5_000), dsPlayer('1003', 0), dsPlayer('1009', 10)],
                    'b' => null,
                ],
                'expected' => ['a' => 4],
            ]);

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormResults,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-11-27'],
        ]);

        (new FetchDesertStormResults($import))->handle();

        $registrants = $match->registrants()->get()->keyBy('uid');

        expect($registrants['1001']->played)->toBeTrue()
            ->and($registrants['1001']->score)->toBe(5_000)
            ->and($registrants['1002']->played)->toBeFalse()
            ->and($registrants['1003']->played)->toBeTrue()
            ->and($registrants['1003']->score)->toBe(0)
            ->and($registrants['1004']->played)->toBeFalse()
            ->and($registrants['1009']->played)->toBeTrue()
            ->and($registrants['1009']->role)->toBeNull()
            ->and($registrants['1009']->hero_power)->toBe(0)
            ->and($match->fresh()->participants_synced_at)->not->toBeNull()
            ->and($import->fresh()->results)->toMatchArray([
                'match_on' => '2026-11-27',
                'squads' => ['a' => ['played' => 3, 'missed' => 2]],
                'unavailable' => ['b'],
                'mismatched' => ['a' => ['history' => 4, 'mail' => 3]],
            ]);
    });

    it('fails so the retry runs when neither squad has results', function () {
        $team = dsSyncTeam();

        $this->mock(DesertStormReader::class)
            ->shouldReceive('readResults')->once()
            ->andReturn(['members' => [], 'results' => ['a' => null, 'b' => null], 'expected' => []]);

        $import = Import::factory()->for($team)->create([
            'type' => ImportType::DesertStormResults,
            'payload' => ['alliance_id' => DS_ALLIANCE, 'match_on' => '2026-11-27'],
        ]);

        $job = (new FetchDesertStormResults($import))->withFakeQueueInteractions();
        $job->handle();

        $job->assertFailed();
        expect(DesertStormMatch::whereNotNull('participants_synced_at')->count())->toBe(0);
    });
});
