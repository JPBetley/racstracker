<?php

use App\Enums\DesertStormSquad;
use App\Models\ConductorAssignment;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\DesertStormSlot;
use App\Models\Member;
use App\Models\Score;
use App\Models\Season;
use App\Models\SeasonSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\SeasonSnapshotFactory;
use Livewire\Livewire;

/**
 * A user whose team is RACS, with a season set up and standings read at the given moment.
 *
 * RACS sits 2nd in faction 1 next to RICH, and faction 2 has FAT and SLIM in the same tier.
 */
function dashboardSeason(CarbonImmutable $takenAt, array $ours = []): User
{
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $team->update(['alliance_id' => 'ours']);
    $season = Season::factory()->for($team)->create();

    SeasonSnapshot::factory()->for($team)->for($season)->create([
        'taken_at' => $takenAt,
        'alliances' => [
            SeasonSnapshotFactory::alliance(['alliance_id' => 'rich', 'abbr' => 'RICH', 'faction' => 1, 'matchup_rank' => 1, 'spice' => 8_000_000]),
            SeasonSnapshotFactory::alliance(['alliance_id' => 'ours', 'abbr' => 'RACS', 'faction' => 1, 'matchup_rank' => 2, 'spice' => 6_000_000, 'ancillaries' => 4, ...$ours]),
            SeasonSnapshotFactory::alliance(['alliance_id' => 'fat', 'abbr' => 'FAT', 'faction' => 2, 'matchup_rank' => 1, 'spice' => 5_000_000, 'ancillaries' => 4]),
            SeasonSnapshotFactory::alliance(['alliance_id' => 'slim', 'abbr' => 'SLIM', 'faction' => 2, 'matchup_rank' => 2, 'spice' => 1_000_000]),
        ],
    ]);

    return $user;
}

test('guests are redirected to the login page', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this
        ->actingAs($user)
        ->get(route('dashboard'));

    $response->assertOk();
});
test('the dashboard shows who has the train today and tomorrow', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $today = Member::factory()->for($team)->create(['name' => 'Ashwood']);
    $tomorrow = Member::factory()->for($team)->create(['name' => 'Bexley']);

    ConductorAssignment::factory()->for($team)->for($today)->on(CarbonImmutable::today())->create();
    ConductorAssignment::factory()->for($team)->for($tomorrow)->on(CarbonImmutable::today()->addDay())->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertSeeHtml('data-test="dashboard-conductor-today"')
        ->assertSeeHtml('data-test="dashboard-conductor-tomorrow"')
        ->assertSee('Ashwood')
        ->assertSee('Bexley');
});

test('the conductor card shows both conductors on a day, the mvp first', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $second = Member::factory()->for($team)->create(['name' => 'Ashwood']);
    $mvp = Member::factory()->for($team)->create(['name' => 'Bexley']);

    ConductorAssignment::factory()->for($team)->for($second)->on(CarbonImmutable::today())->create();
    ConductorAssignment::factory()->for($team)->for($mvp)->on(CarbonImmutable::today())->mvp()->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertSeeInOrder(['Bexley', 'Ashwood']);
});

test('the conductor card marks a missing second conductor as open', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::today())->create();
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::today()->addDay())->create();
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::today()->addDay())->create();

    $html = Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->html();

    expect(substr_count($html, 'data-test="dashboard-conductor-open"'))->toBe(1);
});

test('a day with nobody assigned is not shown as two open slots', function () {
    $user = User::factory()->create();

    $html = Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->html();

    expect($html)->not->toContain('data-test="dashboard-conductor-open"')
        ->and(substr_count($html, 'Nobody assigned'))->toBe(2);
});

test('the conductor card marks an mvp day', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create();

    ConductorAssignment::factory()->for($team)->for($member)->on(CarbonImmutable::today())->mvp()->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertSeeHtml('data-test="dashboard-conductor-mvp-badge"');
});

test('the conductor card says so when a day is unassigned', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertSee('Nobody assigned');
});

test('the conductor card ignores days outside today and tomorrow', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $past = Member::factory()->for($team)->create(['name' => 'Yesterday']);
    $future = Member::factory()->for($team)->create(['name' => 'DayAfter']);

    ConductorAssignment::factory()->for($team)->for($past)->on(CarbonImmutable::today()->subDay())->create();
    ConductorAssignment::factory()->for($team)->for($future)->on(CarbonImmutable::today()->addDays(2))->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertDontSee('Yesterday')
        ->assertDontSee('DayAfter');
});

test('the conductor card only shows the current team', function () {
    $user = User::factory()->create();
    $other = Member::factory()->create(['name' => 'Outsider']);

    ConductorAssignment::factory()
        ->for($other->team)
        ->for($other)
        ->on(CarbonImmutable::today())
        ->create();

    Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->call('setTimezone', 'UTC')
        ->assertDontSee('Outsider');
});

test('the conductor card holds a skeleton until the browser reports its timezone', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create(['name' => 'Ashwood']);

    ConductorAssignment::factory()->for($team)->for($member)->on(CarbonImmutable::today())->create();

    // No probe yet: naming a conductor here would guess the day in UTC.
    $component = Livewire::actingAs($user)
        ->test('upcoming-conductors')
        ->assertSeeHtml('data-test="dashboard-conductor-skeleton"')
        ->assertDontSee('Ashwood');

    $component->call('setTimezone', 'UTC')
        ->assertDontSeeHtml('data-test="dashboard-conductor-skeleton"')
        ->assertSee('Ashwood');
});

test('the top vs card ranks the three highest scorers of the latest week', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $week = CarbonImmutable::parse('2026-08-10');

    foreach (['Ashwood' => 500, 'Bexley' => 900, 'Corvid' => 700, 'Drayton' => 100] as $name => $points) {
        $member = Member::factory()->for($team)->create(['name' => $name]);
        Score::factory()->for($member)->forWeek($week)->create(['points' => $points]);
    }

    $leaders = Livewire::actingAs($user)
        ->test('top-vs-scores')
        ->assertSee('Aug 10 – Aug 15')
        ->assertDontSee('Drayton')
        ->instance()
        ->leaders();

    expect(collect($leaders)->map(fn ($score) => $score->member->name)->all())
        ->toBe(['Bexley', 'Corvid', 'Ashwood']);
});

test('the top vs card reads the most recent week on record', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $old = Member::factory()->for($team)->create(['name' => 'OldWeek']);
    $recent = Member::factory()->for($team)->create(['name' => 'RecentWeek']);

    Score::factory()->for($old)->forWeek(CarbonImmutable::parse('2026-08-03'))->create(['points' => 9_000_000]);
    Score::factory()->for($recent)->forWeek(CarbonImmutable::parse('2026-08-10'))->create(['points' => 10]);

    Livewire::actingAs($user)
        ->test('top-vs-scores')
        ->assertSee('RecentWeek')
        ->assertDontSee('OldWeek');
});

test('the top vs card breaks a tie by name', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $week = CarbonImmutable::parse('2026-08-10');

    foreach (['Corvid', 'Ashwood', 'Bexley'] as $name) {
        $member = Member::factory()->for($team)->create(['name' => $name]);
        Score::factory()->for($member)->forWeek($week)->create(['points' => 500]);
    }

    $leaders = Livewire::actingAs($user)->test('top-vs-scores')->instance()->leaders();

    expect(collect($leaders)->map(fn ($score) => $score->member->name)->all())
        ->toBe(['Ashwood', 'Bexley', 'Corvid']);
});

test('the top vs card ignores other teams', function () {
    $user = User::factory()->create();
    $outsider = Member::factory()->create(['name' => 'Outsider']);

    Score::factory()->for($outsider)->forWeek(CarbonImmutable::parse('2026-08-10'))->create(['points' => 9_000_000]);

    Livewire::actingAs($user)
        ->test('top-vs-scores')
        ->assertDontSee('Outsider')
        ->assertSeeHtml('data-test="dashboard-top-vs-empty"');
});

test('the top vs card says so when no scores exist', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('top-vs-scores')
        ->assertSeeHtml('data-test="dashboard-top-vs-empty"')
        ->assertSee('No scores recorded yet');
});

test('the dashboard leads with spice while standings were read within the last week', function () {
    $user = dashboardSeason(CarbonImmutable::now()->subDays(6));

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtml('data-test="dashboard-season-mode"')
        ->assertSeeHtml('data-test="dashboard-spice-standings"')
        ->assertSeeHtml('data-test="dashboard-spice-at-risk"')
        ->assertSeeHtml('data-test="dashboard-desert-storm"')
        ->assertSeeHtml('data-test="dashboard-vs-minimum"');
});

test('the dashboard falls back to off-season once standings are over a week old', function () {
    $user = dashboardSeason(CarbonImmutable::now()->subDays(8));

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtml('data-test="dashboard-off-season-mode"')
        ->assertDontSeeHtml('data-test="dashboard-spice-standings"')
        ->assertDontSeeHtml('data-test="dashboard-spice-at-risk"')
        ->assertSeeHtml('data-test="dashboard-desert-storm"')
        ->assertSeeHtml('data-test="dashboard-vs-minimum"');
});

test('the dashboard is off-season when no season is set up', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSeeHtml('data-test="dashboard-off-season-mode"');
});

test('the spice standings card totals each faction and lists our tier', function () {
    $user = dashboardSeason(CarbonImmutable::now()->subHour());

    $factions = Livewire::actingAs($user)
        ->test('spice-standings')
        ->assertSee('Scarlet Legion')
        ->assertSee('Golden Tribe')
        ->assertSee('Our faction')
        ->assertSee('leads by 8M')
        ->assertSee('behind by 8M')
        ->assertSeeHtml('data-test="dashboard-spice-row-RACS"')
        ->assertSeeHtml('data-test="dashboard-spice-row-SLIM"')
        ->instance()
        ->factions();

    expect($factions->pluck('total', 'faction')->all())->toBe([1 => 14_000_000, 2 => 6_000_000]);
});

test('the spice at risk card shows our losses and the richest enemy in our tier', function () {
    $user = dashboardSeason(CarbonImmutable::now()->subHour());

    Livewire::actingAs($user)
        ->test('spice-at-risk')
        ->assertSee('RACS holds 6,000,000')
        ->assertSee('#2 overall')
        ->assertSeeInOrder(['Full wipe', '1,800,000'])
        ->assertSeeInOrder(['Main building', '600,000'])
        ->assertSeeInOrder(['Each ancillary', '300,000'])
        ->assertSee('Richest target in our tier: FAT, 1,500,000 on a full wipe');
});

test('the spice at risk card says so when our alliance is missing from the standings', function () {
    $user = dashboardSeason(CarbonImmutable::now()->subHour(), ['alliance_id' => 'someone-else']);

    Livewire::actingAs($user)
        ->test('spice-at-risk')
        ->assertSeeHtml('data-test="dashboard-spice-at-risk-empty"');
});

test('the vs minimum card counts who reached it and names the furthest short', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-16 12:00'));

    $user = User::factory()->create();
    $team = $user->currentTeam;
    $team->update(['vs_minimum' => 5_000_000]);

    foreach (['Ashwood' => 9_000_000, 'Bexley' => 5_000_000, 'Corvid' => 4_000_000, 'Drayton' => 1_000_000] as $name => $points) {
        $member = Member::factory()->for($team)->create(['name' => $name]);
        Score::factory()->for($member)->forWeek(CarbonImmutable::parse('2026-08-10'))->create(['points' => $points]);
    }

    Livewire::actingAs($user)
        ->test('vs-minimum-week')
        ->assertSee('Aug 10 – Aug 15')
        ->assertSee('final')
        ->assertSee('2 / 4')
        ->assertSee('Missed')
        ->assertSeeInOrder(['Drayton', 'Corvid'])
        ->assertDontSee('Ashwood');
});

test('the vs minimum card reads a week still being played as so far', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-12 12:00'));

    $user = User::factory()->create();
    $team = $user->currentTeam;
    $team->update(['vs_minimum' => 5_000_000]);

    $member = Member::factory()->for($team)->create(['name' => 'Corvid']);
    Score::factory()->for($member)->forWeek(CarbonImmutable::parse('2026-08-10'))->create(['points' => 4_000_000]);

    Livewire::actingAs($user)
        ->test('vs-minimum-week')
        ->assertSee('in progress')
        ->assertSee('Below so far');
});

test('the vs minimum card caps the names it lists', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $team->update(['vs_minimum' => 5_000_000]);

    foreach (range(1, 6) as $i) {
        $member = Member::factory()->for($team)->create();
        Score::factory()->for($member)->forWeek(CarbonImmutable::parse('2026-08-10'))->create(['points' => $i]);
    }

    Livewire::actingAs($user)
        ->test('vs-minimum-week')
        ->assertSee('and 2 more');
});

test('the vs minimum card asks for a minimum when none is set', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('vs-minimum-week')
        ->assertSeeHtml('data-test="dashboard-vs-minimum-unset"');
});

test('the desert storm card shows each squad for the upcoming friday', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-12 12:00', 'UTC'));

    $user = User::factory()->create();
    $team = $user->currentTeam;
    $friday = DesertStormMatch::upcomingMatchDate(now())->toDateString();

    $ready = DesertStormMatch::factory()->for($team)->squad(DesertStormSquad::A)->on($friday)->withRegistrants()->create();
    $registrants = DesertStormRegistrant::factory()->count(2)->for($ready, 'match')->create();
    foreach ($registrants->values() as $index => $registrant) {
        DesertStormSlot::factory()->for($ready, 'match')->create(['position' => $index + 1, 'desert_storm_registrant_id' => $registrant->id]);
    }

    $open = DesertStormMatch::factory()->for($team)->squad(DesertStormSquad::B)->on($friday)->withRegistrants()->create();
    DesertStormRegistrant::factory()->count(3)->for($open, 'match')->create();

    Livewire::actingAs($user)
        ->test('next-desert-storm')
        ->assertSee(CarbonImmutable::parse($friday)->format('D M j'))
        ->assertSee('in 2 days')
        ->assertSeeInOrder(['Team A', '2 registered', '2 / 20 starters placed', 'Lineup set'])
        ->assertSeeInOrder(['Team B', '3 registered', '0 / 20 starters placed', 'Open slots']);
});

test('the desert storm card waits for registrations that have not been synced', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('next-desert-storm')
        ->assertSee('Registrations not synced yet')
        ->assertDontSeeHtml('data-test="dashboard-desert-storm-ready"');
});
