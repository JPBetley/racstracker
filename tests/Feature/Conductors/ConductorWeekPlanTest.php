<?php

use App\Enums\DesertStormSquad;
use App\Models\ConductorAssignment;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\Member;
use App\Models\Score;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Livewire;

// 2025-01-12 is a Sunday, the day the week is planned on. The VS week deciding
// eligibility is the one that just closed, starting Monday 2025-01-06.
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2025-01-12 10:00:00'));
});

/**
 * @return array{0: User, 1: Team}
 */
function planUserWithTeam(int $trainVsRequirement = 0, bool $desertStorm = false): array
{
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $team->update([
        'train_vs_requirement' => $trainVsRequirement,
        'train_desert_storm_requirement' => $desertStorm,
    ]);

    return [$user, $team->fresh()];
}

/**
 * Add a member to the roster with a score for the deciding VS week.
 */
function planMember(Team $team, string $name, ?int $points = null): Member
{
    $member = Member::factory()->for($team)->create(['name' => $name]);

    if ($points !== null) {
        Score::factory()->for($member)->forWeek(CarbonImmutable::parse('2025-01-06'))->create(['points' => $points]);
    }

    return $member;
}

test('guests are redirected from the plan page', function () {
    User::factory()->create();

    $this->get(route('conductors.plan'))->assertRedirect(route('login'));
});

test('the plan page loads for an authenticated team member', function () {
    [$user] = planUserWithTeam();

    $this->actingAs($user)
        ->get(route('conductors.plan'))
        ->assertOk();
});

test('the planned week runs from the coming sunday through saturday', function () {
    [$user] = planUserWithTeam();

    $component = Livewire::actingAs($user)->test('pages::conductors.plan')->instance();

    expect($component->planStart()->toDateString())->toBe('2025-01-12')
        ->and($component->scoreWeekStart()->toDateString())->toBe('2025-01-06')
        ->and(collect($component->conductorDays())->map->toDateString()->all())
        ->toBe(['2025-01-13', '2025-01-14', '2025-01-15', '2025-01-16', '2025-01-17', '2025-01-18']);
});

test('opening the wizard mid week stays on the week that opened last sunday', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now));

    [$user] = planUserWithTeam();

    $component = Livewire::actingAs($user)->test('pages::conductors.plan')->instance();

    expect($component->planStart()->toDateString())->toBe('2025-01-12')
        ->and($component->scoreWeekStart()->toDateString())->toBe('2025-01-06')
        ->and($component->desertStormDate()->toDateString())->toBe('2025-01-10');
})->with([
    'monday' => '2025-01-13 10:00:00',
    'tuesday' => '2025-01-14 10:00:00',
    'saturday' => '2025-01-18 23:00:00',
]);

test('the planner rolls to the new week on sunday', function () {
    $this->travelTo(CarbonImmutable::parse('2025-01-19 00:30:00'));

    [$user] = planUserWithTeam();

    $component = Livewire::actingAs($user)->test('pages::conductors.plan')->instance();

    expect($component->planStart()->toDateString())->toBe('2025-01-19')
        ->and($component->scoreWeekStart()->toDateString())->toBe('2025-01-13');
});

test('members below the train vs requirement are not candidates', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1_000);

    planMember($team, 'Ashwood', 1_500);
    planMember($team, 'Bexley', 500);

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->all())->toBe(['Ashwood']);
});

test('the threshold step lists the roster by score, highest first', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Ashwood', 500);
    planMember($team, 'Bexley', 1_500);
    planMember($team, 'Corvid'); // no score at all
    planMember($team, 'Drayton', 1_000);

    $rows = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->rows();

    expect(collect($rows)->pluck('member.name')->all())->toBe(['Bexley', 'Drayton', 'Ashwood', 'Corvid']);
});

test('the threshold table renders in score order', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Ashwood', 500);
    planMember($team, 'Bexley', 1_500);
    planMember($team, 'Corvid');
    planMember($team, 'Drayton', 1_000);

    $html = Livewire::actingAs($user)->test('pages::conductors.plan')->html();

    preg_match_all('/<span class="font-medium">([^<]+)<\/span>/', $html, $matches);

    expect($matches[1])->toBe(['Bexley', 'Drayton', 'Ashwood', 'Corvid']);
});

test('members on the same score are listed by name', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Corvid', 1_000);
    planMember($team, 'Ashwood', 1_000);
    planMember($team, 'Bexley', 1_000);

    $rows = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->rows();

    expect(collect($rows)->pluck('member.name')->all())->toBe(['Ashwood', 'Bexley', 'Corvid']);
});

test('a requirement of zero admits every active member', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 0);

    planMember($team, 'Ashwood', 1_500);
    planMember($team, 'Bexley'); // no score at all

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->sort()->values()->all())->toBe(['Ashwood', 'Bexley']);
});

test('a member with no score for the week counts as zero points', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1);

    planMember($team, 'Ashwood', 1_500);
    planMember($team, 'Bexley');

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->all())->toBe(['Ashwood']);
});

test('inactive members are never candidates', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Ashwood', 1_500);
    Member::factory()->for($team)->inactive()->create(['name' => 'Departed']);

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->all())->toBe(['Ashwood']);
});

test('the desert storm step is skipped when the team does not require it', function () {
    [$user, $team] = planUserWithTeam(desertStorm: false);

    planMember($team, 'Ashwood', 1_500);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->assertSet('step', 3)
        ->call('previousStep')
        ->assertSet('step', 1);
});

test('the desert storm step is shown when the team requires it', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    planMember($team, 'Ashwood', 1_500);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->assertSet('step', 2)
        ->assertSeeHtml('data-test="plan-desert-storm-step"');
});

test('desert storm participation starts ticked for everyone eligible', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    $ashwood = planMember($team, 'Ashwood', 1_500);
    $bexley = planMember($team, 'Bexley', 1_200);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->assertSet("desertStorm.{$ashwood->id}", true)
        ->assertSet("desertStorm.{$bexley->id}", true);
});

test('desert storm participation is ticked from the synced results for the friday before', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    $ashwood = planMember($team, 'Ashwood', 1_500);
    $bexley = planMember($team, 'Bexley', 1_200);
    $corwin = planMember($team, 'Corwin', 1_100);

    $teamA = DesertStormMatch::factory()->for($team)->on('2025-01-10')->withResults()->create();
    $teamB = DesertStormMatch::factory()->for($team)->on('2025-01-10')->squad(DesertStormSquad::B)->withResults()->create();
    DesertStormRegistrant::factory()->for($teamA, 'match')->played()->create(['member_id' => $ashwood->id]);
    DesertStormRegistrant::factory()->for($teamA, 'match')->missed()->create(['member_id' => $bexley->id]);
    DesertStormRegistrant::factory()->for($teamB, 'match')->sub()->played()->create(['member_id' => $corwin->id]);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->assertSet("desertStorm.{$ashwood->id}", true)
        ->assertSet("desertStorm.{$bexley->id}", false)
        ->assertSet("desertStorm.{$corwin->id}", true)
        ->call('nextStep')
        ->assertSee('Ticked from the synced results for Fri Jan 10.');
});

test('unticking desert storm drops a member from the candidates', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    planMember($team, 'Ashwood', 1_500);
    $bexley = planMember($team, 'Bexley', 1_200);

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->set("desertStorm.{$bexley->id}", false)
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->all())->toBe(['Ashwood']);
});

test('desert storm participation is ignored when the team does not require it', function () {
    [$user, $team] = planUserWithTeam(desertStorm: false);

    planMember($team, 'Ashwood', 1_500);
    $bexley = planMember($team, 'Bexley', 1_200);

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->set("desertStorm.{$bexley->id}", false)
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->sort()->values()->all())->toBe(['Ashwood', 'Bexley']);
});

test('candidates run from never conducted through to the most recent turn', function () {
    [$user, $team] = planUserWithTeam();

    $never = planMember($team, 'Never', 1_000);
    $recent = planMember($team, 'Recent', 1_000);
    $old = planMember($team, 'Old', 1_000);

    ConductorAssignment::factory()->for($team)->for($recent)->on(CarbonImmutable::parse('2025-01-09'))->create();
    ConductorAssignment::factory()->for($team)->for($old)->on(CarbonImmutable::parse('2024-11-02'))->create();

    $candidates = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->instance()
        ->candidates();

    expect(collect($candidates)->pluck('member.name')->all())->toBe(['Never', 'Old', 'Recent'])
        ->and($candidates[0]['member']->id)->toBe($never->id)
        ->and($candidates[0]['lastConductedOn'])->toBeNull()
        ->and($candidates[2]['lastConductedOn']->toDateString())->toBe('2025-01-09');
});

/**
 * Add members named after each letter, all on the same score.
 *
 * @return Collection<string, Member>
 */
function planLetters(Team $team, string $from, string $to): Collection
{
    return collect(range($from, $to))
        ->mapWithKeys(fn (string $name): array => [$name => planMember($team, $name, 1_000)]);
}

test('reaching the assign step pre-fills every slot but the mvp\'s from the candidate list', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'N');

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')  // -> candidates
        ->call('nextStep'); // -> assign

    $component->assertSet('step', 4)
        ->assertSet('mvpMemberId', null);

    // Nobody has conducted, so the order falls through to name. Sunday's first
    // slot is the MVP's, and the fourteenth member is left over.
    expect($component->get('selections'))->toBe([
        '2025-01-12' => [1 => $members['A']->id],
        '2025-01-13' => [$members['B']->id, $members['C']->id],
        '2025-01-14' => [$members['D']->id, $members['E']->id],
        '2025-01-15' => [$members['F']->id, $members['G']->id],
        '2025-01-16' => [$members['H']->id, $members['I']->id],
        '2025-01-17' => [$members['J']->id, $members['K']->id],
        '2025-01-18' => [$members['L']->id, $members['M']->id],
    ]);
});

test('slots are left unassigned when there are fewer candidates than slots', function () {
    [$user, $team] = planUserWithTeam();

    $ashwood = planMember($team, 'Ashwood', 1_000);

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->assertSeeHtml('data-test="plan-candidates-short"')
        ->call('nextStep');

    expect($component->get('selections'))->toBe([
        '2025-01-12' => [1 => $ashwood->id],
        '2025-01-13' => [null, null],
        '2025-01-14' => [null, null],
        '2025-01-15' => [null, null],
        '2025-01-16' => [null, null],
        '2025-01-17' => [null, null],
        '2025-01-18' => [null, null],
    ]);
});

test('a week already scheduled one per day only has its open slots filled', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'P');

    // The week as it was planned before the second slot: the MVP on Sunday and
    // one conductor a day after it.
    $onRecord = ['2025-01-12' => 'A', '2025-01-13' => 'B', '2025-01-14' => 'C', '2025-01-15' => 'D', '2025-01-16' => 'E', '2025-01-17' => 'F', '2025-01-18' => 'G'];

    foreach ($onRecord as $date => $name) {
        ConductorAssignment::factory()->for($team)->for($members[$name])->on(CarbonImmutable::parse($date))
            ->create(['is_mvp' => $date === '2025-01-12']);
    }

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->assertSeeHtml('data-test="plan-candidate-scheduled"')
        ->call('nextStep')
        ->assertSeeHtml('data-test="plan-existing-warning"')
        ->assertSet('mvpMemberId', $members['A']->id);

    expect($component->get('selections'))->toBe([
        '2025-01-12' => [1 => $members['H']->id],
        '2025-01-13' => [$members['B']->id, $members['I']->id],
        '2025-01-14' => [$members['C']->id, $members['J']->id],
        '2025-01-15' => [$members['D']->id, $members['K']->id],
        '2025-01-16' => [$members['E']->id, $members['L']->id],
        '2025-01-17' => [$members['F']->id, $members['M']->id],
        '2025-01-18' => [$members['G']->id, $members['N']->id],
    ]);

    $existingIds = $team->conductorAssignments()->pluck('id');

    $component->call('save')->assertHasNoErrors();

    expect($team->conductorAssignments()->count())->toBe(14)
        ->and($team->conductorAssignments()->whereIn('id', $existingIds)->count())->toBe(7)
        ->and($team->conductorAssignments()->where('is_mvp', true)->pluck('member_id')->all())->toBe([$members['A']->id]);
});

test('a conductor on record stays selectable even when no longer a candidate', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1_000);

    planMember($team, 'Ashwood', 1_500);
    $bexley = planMember($team, 'Bexley', 500);

    ConductorAssignment::factory()->for($team)->for($bexley)->on(CarbonImmutable::parse('2025-01-14'))->create();

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep');

    expect($component->get('selections')['2025-01-14'][0])->toBe($bexley->id)
        ->and(collect($component->instance()->optionsFor('2025-01-14', 0))->pluck('id'))->toContain($bexley->id)
        ->and(collect($component->instance()->optionsFor('2025-01-15', 0))->pluck('id'))->not->toContain($bexley->id);
});

test('stepping back and forward keeps picks that are still candidates', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    $members = planLetters($team, 'A', 'O');

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')  // -> desert storm
        ->call('nextStep')  // -> candidates
        ->call('nextStep')  // -> assign
        ->set('selections.2025-01-13.1', $members['O']->id)
        ->call('previousStep')
        ->call('nextStep');

    expect($component->get('selections')['2025-01-13'][1])->toBe($members['O']->id);
});

test('a member unticked after being picked is dropped from the day', function () {
    [$user, $team] = planUserWithTeam(desertStorm: true);

    $members = planLetters($team, 'A', 'O');

    $component = Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->call('nextStep');

    // A takes Sunday's second slot, so B opens Monday.
    expect($component->get('selections')['2025-01-13'][0])->toBe($members['B']->id);

    $component->call('previousStep')  // -> candidates
        ->call('previousStep')        // -> desert storm
        ->set("desertStorm.{$members['B']->id}", false)
        ->call('nextStep')
        ->call('nextStep');

    // The dropped member's slot is refilled from whoever is left over.
    expect($component->get('selections')['2025-01-13'][0])->toBe($members['N']->id)
        ->and(collect($component->get('selections'))->flatten()->contains($members['B']->id))->toBeFalse();
});

test('saving writes the whole week with the mvp first on the sunday', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'N');

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('mvpMemberId', $members['N']->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('conductors.index'));

    expect($team->conductorAssignments()->count())->toBe(14);

    $this->assertDatabaseHas('conductor_assignments', [
        'team_id' => $team->id,
        'member_id' => $members['N']->id,
        'assigned_on' => '2025-01-12 00:00:00',
        'is_mvp' => true,
    ]);

    $this->assertDatabaseHas('conductor_assignments', [
        'team_id' => $team->id,
        'member_id' => $members['A']->id,
        'assigned_on' => '2025-01-12 00:00:00',
        'is_mvp' => false,
    ]);

    $this->assertDatabaseHas('conductor_assignments', [
        'team_id' => $team->id,
        'member_id' => $members['C']->id,
        'assigned_on' => '2025-01-13 00:00:00',
        'is_mvp' => false,
    ]);

    expect($team->conductorAssignments()->where('is_mvp', true)->count())->toBe(1);
});

test('unassigned slots produce no records', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1);

    $ashwood = planMember($team, 'Ashwood', 1_000);
    $bexley = planMember($team, 'Bexley'); // no score, so eligible for MVP but not a candidate

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('selections.2025-01-12.1', null)
        ->set('selections.2025-01-13.0', $ashwood->id)
        ->set('mvpMemberId', $bexley->id)
        ->call('save')
        ->assertHasNoErrors();

    // The MVP Sunday plus the one slot Ashwood could fill.
    expect($team->conductorAssignments()->count())->toBe(2)
        ->and($team->conductorAssignments()->where('member_id', $ashwood->id)->value('assigned_on')->toDateString())
        ->toBe('2025-01-13');
});

test('clearing or replacing a conductor on record amends the day', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1);

    $ashwood = planMember($team, 'Ashwood', 1_000);
    $bexley = planMember($team, 'Bexley'); // no score, so eligible for MVP but not a candidate
    $corvid = planMember($team, 'Corvid');

    ConductorAssignment::factory()->for($team)->for($bexley)->on(CarbonImmutable::parse('2025-01-13'))->create();
    $kept = ConductorAssignment::factory()->for($team)->for($corvid)->on(CarbonImmutable::parse('2025-01-14'))->create();
    ConductorAssignment::factory()->for($team)->for($bexley)->on(CarbonImmutable::parse('2025-01-15'))->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->assertSeeHtml('data-test="plan-existing-warning"')
        ->set('selections.2025-01-12.1', null)
        ->set('selections.2025-01-13.0', $ashwood->id)
        ->set('selections.2025-01-15.0', null)
        ->set('mvpMemberId', $bexley->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($team->conductorAssignments()->whereDate('assigned_on', '2025-01-13')->pluck('member_id')->all())->toBe([$ashwood->id])
        ->and($kept->fresh())->not->toBeNull()
        ->and($team->conductorAssignments()->whereDate('assigned_on', '2025-01-15')->exists())->toBeFalse();
});

test('a member cannot be scheduled twice in the same week', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'F');

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('selections.2025-01-14.0', $members['B']->id)
        ->set('mvpMemberId', $members['F']->id)
        ->call('save')
        ->assertHasErrors('selections');

    expect($team->conductorAssignments()->count())->toBe(0);
});

test('the mvp cannot also conduct another day that week', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'F');

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('mvpMemberId', $members['B']->id)
        ->call('save')
        ->assertHasErrors('selections');
});

test('the mvp cannot also take sunday\'s second slot', function () {
    [$user, $team] = planUserWithTeam();

    $members = planLetters($team, 'A', 'B');

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->assertSet('selections.2025-01-12.1', $members['A']->id)
        ->set('mvpMemberId', $members['A']->id)
        ->call('save')
        ->assertHasErrors('selections');
});

test('slots beyond the daily cap are ignored when saving', function () {
    [$user, $team] = planUserWithTeam(trainVsRequirement: 1);

    planLetters($team, 'A', 'D');
    $mvp = planMember($team, 'Mvp'); // no score, so not a candidate
    $extra = planMember($team, 'Extra');

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('selections.2025-01-13.2', $extra->id)
        ->set('mvpMemberId', $mvp->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($team->conductorAssignments()->whereDate('assigned_on', '2025-01-13')->count())->toBe(2)
        ->and($team->conductorAssignments()->where('member_id', $extra->id)->exists())->toBeFalse();
});

test('an mvp must be picked before the week can be saved', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Ashwood', 1_000);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->call('save')
        ->assertHasErrors('mvpMemberId');

    expect($team->conductorAssignments()->count())->toBe(0);
});

test('a member from another team cannot be scheduled', function () {
    [$user, $team] = planUserWithTeam();

    planMember($team, 'Ashwood', 1_000);
    $outsider = Member::factory()->create(['name' => 'Outsider']);

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->set('mvpMemberId', $outsider->id)
        ->call('save')
        ->assertHasErrors('mvpMemberId');

    expect($team->conductorAssignments()->count())->toBe(0);
});

test('a day already assigned in the planned week is flagged before saving', function () {
    [$user, $team] = planUserWithTeam();

    $ashwood = planMember($team, 'Ashwood', 1_000);

    ConductorAssignment::factory()->for($team)->for($ashwood)->on(CarbonImmutable::parse('2025-01-16'))->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.plan')
        ->call('nextStep')
        ->call('nextStep')
        ->assertSeeHtml('data-test="plan-existing-warning"');
});

test('the conductors page links to the planner', function () {
    [$user] = planUserWithTeam();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSeeHtml('data-test="conductor-plan-button"');
});
