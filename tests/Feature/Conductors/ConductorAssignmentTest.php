<?php

use App\Models\ConductorAssignment;
use App\Models\Member;
use App\Models\MemberAlias;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

test('guests are redirected from the conductors page', function () {
    User::factory()->create();

    $this->get(route('conductors.index'))->assertRedirect(route('login'));
});

test('conductors page loads for an authenticated team member', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('conductors.index'))
        ->assertOk();
});

test('a conductor can be assigned to a day', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'team_id' => $team->id,
        'member_id' => $member->id,
        'assigned_on' => '2026-08-16 00:00:00',
    ]);
});

test('a day can have two conductors', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    expect($team->conductorAssignments()->whereDate('assigned_on', '2026-08-16')->count())->toBe(2);
});

test('a day cannot have more than two conductors', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasErrors('assignedOn');
});

test('a member cannot conduct twice on the same day', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create();
    ConductorAssignment::factory()->for($team)->for($member)->on(CarbonImmutable::parse('2026-08-16'))->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasErrors('assignedOn');
});

test('editing one of a full day\'s conductors does not count against itself', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $editing = ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $replacement = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $editing->id)
        ->set('memberId', $replacement->id)
        ->call('saveAssignment')
        ->assertHasNoErrors();

    expect($editing->fresh()->member_id)->toBe($replacement->id);
});

test('the same day can be assigned in different teams', function () {
    $user = User::factory()->create();
    ConductorAssignment::factory()->for(Team::factory())->on(CarbonImmutable::parse('2026-08-16'))->create();
    $member = Member::factory()->for($user->currentTeam)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'team_id' => $user->currentTeam->id,
        'assigned_on' => '2026-08-16 00:00:00',
    ]);
});

test('a member from another team cannot be assigned', function () {
    $user = User::factory()->create();
    $outsider = Member::factory()->for(Team::factory())->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $outsider->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasErrors('memberId');

    $this->assertDatabaseCount('conductor_assignments', 0);
});

test('an assignment can be edited', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $assignment = ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $replacement = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $assignment->id)
        ->assertSet('memberId', $assignment->member_id)
        ->assertSet('assignedOn', '2026-08-16')
        ->set('memberId', $replacement->id)
        ->set('assignedOn', '2026-08-17')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'id' => $assignment->id,
        'member_id' => $replacement->id,
        'assigned_on' => '2026-08-17 00:00:00',
    ]);
});

test('an assignment keeps its own date when edited', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $assignment = ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-16'))->create();
    $replacement = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $assignment->id)
        ->set('memberId', $replacement->id)
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'id' => $assignment->id,
        'member_id' => $replacement->id,
        'assigned_on' => '2026-08-16 00:00:00',
    ]);
});

test('an assignment can be deleted', function () {
    $user = User::factory()->create();
    $assignment = ConductorAssignment::factory()->for($user->currentTeam)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('deleteAssignment', $assignment->id);

    $this->assertDatabaseMissing('conductor_assignments', ['id' => $assignment->id]);
});

test('the history lists the newest assignment first with its day of the week', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    ConductorAssignment::factory()
        ->for($team)
        ->for(Member::factory()->for($team)->create(['name' => 'Earlier']))
        ->on(CarbonImmutable::parse('2026-08-14'))
        ->create();

    ConductorAssignment::factory()
        ->for($team)
        ->for(Member::factory()->for($team)->create(['name' => 'Later']))
        ->on(CarbonImmutable::parse('2026-08-16'))
        ->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSeeInOrder(['Aug 16, 2026', 'Sunday', 'Later', 'Aug 14, 2026', 'Friday', 'Earlier']);
});

test('another team\'s assignment cannot be edited or deleted', function () {
    $user = User::factory()->create();
    $foreign = ConductorAssignment::factory()->for(Team::factory())->create();

    $component = Livewire::actingAs($user)->test('pages::conductors.index');

    expect(fn () => $component->call('editAssignment', $foreign->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $component->call('deleteAssignment', $foreign->id))
        ->toThrow(ModelNotFoundException::class);
});

test('the conductor combobox can be searched by a member\'s former names', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create(['name' => 'Ravager']);
    MemberAlias::factory()->for($member)->create(['name' => 'OldRavager']);

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSee('autocomplete="strict"', escape: false)
        ->assertSee('Ravager')
        ->assertSee('<span hidden>OldRavager</span>', escape: false);
});

test('the conductor combobox shows only the current name once a member is selected', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create(['name' => 'Ravager']);
    MemberAlias::factory()->for($member)->create(['name' => 'OldRavager']);

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSee('selected-label="Ravager"', escape: false);
});

test('a former name identical to the current name is not repeated in the combobox', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create(['name' => 'Ravager']);
    MemberAlias::factory()->for($member)->create(['name' => 'Ravager']);

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSee('Ravager')
        ->assertDontSee('<span hidden>', escape: false);
});

test('a conductor can be flagged as MVP when assigned', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->set('isMvp', true)
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'member_id' => $member->id,
        'is_mvp' => true,
    ]);
});

test('an assignment is not MVP by default', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-16')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'member_id' => $member->id,
        'is_mvp' => false,
    ]);
});

test('editing an assignment loads and keeps its MVP flag', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $assignment = ConductorAssignment::factory()->for($team)->mvp()->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $assignment->id)
        ->assertSet('isMvp', true)
        ->call('saveAssignment')
        ->assertHasNoErrors();

    expect($assignment->fresh()->is_mvp)->toBeTrue();
});

test('the MVP flag can be cleared by editing', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $assignment = ConductorAssignment::factory()->for($team)->mvp()->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $assignment->id)
        ->set('isMvp', false)
        ->call('saveAssignment')
        ->assertHasNoErrors();

    expect($assignment->fresh()->is_mvp)->toBeFalse();
});

test('the MVP flag does not leak from an edited assignment into the next one', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $mvp = ConductorAssignment::factory()->for($team)->mvp()->on(CarbonImmutable::parse('2026-08-16'))->create();
    $member = Member::factory()->for($team)->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('editAssignment', $mvp->id)
        ->call('saveAssignment')
        ->call('addAssignment')
        ->assertSet('isMvp', false)
        ->set('memberId', $member->id)
        ->set('assignedOn', '2026-08-17')
        ->call('saveAssignment')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('conductor_assignments', [
        'member_id' => $member->id,
        'is_mvp' => false,
    ]);
});

test('an MVP badge is shown on the row and a plain assignment gets none', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    ConductorAssignment::factory()->for($team)->mvp()->on(CarbonImmutable::parse('2026-08-16'))->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSeeHtml('data-test="conductor-mvp-badge"')
        ->assertSee('MVP');

    ConductorAssignment::query()->update(['is_mvp' => false]);

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertDontSeeHtml('data-test="conductor-mvp-badge"');
});

test('the day badge is colored by how the date compares to today', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-17 12:00:00', 'UTC'));

    $user = User::factory()->create();
    $team = $user->currentTeam;

    foreach (['2026-08-16', '2026-08-17', '2026-08-18'] as $date) {
        ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse($date))->create();
    }

    $component = Livewire::actingAs($user)->test('pages::conductors.index');

    expect($component->instance()->dayColor(CarbonImmutable::parse('2026-08-16')))->toBe('zinc')
        ->and($component->instance()->dayColor(CarbonImmutable::parse('2026-08-17')))->toBe('green')
        ->and($component->instance()->dayColor(CarbonImmutable::parse('2026-08-18')))->toBe('yellow');

    // The badge in the Day column is actually painted with those colors.
    $component->assertSeeHtml('bg-zinc-400/15')
        ->assertSeeHtml('bg-green-400/20')
        ->assertSeeHtml('bg-yellow-400/25');
});

test('the highlighted day follows the browser timezone', function () {
    // 02:00 UTC on the 17th is still the evening of the 16th in New York.
    $this->travelTo(CarbonImmutable::parse('2026-08-17 02:00:00', 'UTC'));

    $user = User::factory()->create();

    $component = Livewire::actingAs($user)->test('pages::conductors.index');

    expect($component->instance()->dayColor(CarbonImmutable::parse('2026-08-17')))->toBe('green');

    $component->call('setTimezone', 'America/New_York');

    expect($component->instance()->dayColor(CarbonImmutable::parse('2026-08-17')))->toBe('yellow');
});

test('a new assignment defaults to the date in the browser timezone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-17 02:00:00', 'UTC'));

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->call('setTimezone', 'America/New_York')
        ->call('addAssignment')
        ->assertSet('assignedOn', '2026-08-16');
});

test('a day with two conductors is one row, mvp first', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $day = CarbonImmutable::parse('2026-08-16');

    ConductorAssignment::factory()->for($team)->for(Member::factory()->for($team)->create(['name' => 'Second']))->on($day)->create();
    ConductorAssignment::factory()->for($team)->for(Member::factory()->for($team)->create(['name' => 'Mvp']))->on($day)->mvp()->create();

    $component = Livewire::actingAs($user)->test('pages::conductors.index');

    $weeks = $component->instance()->weeks();

    expect($weeks)->toHaveCount(1)
        ->and($weeks[0]['days'])->toHaveCount(1)
        ->and($weeks[0]['days'][0]['assignments']->pluck('member.name')->all())->toBe(['Mvp', 'Second']);

    $component->assertSeeInOrder(['Mvp', 'Second']);
});

test('days are grouped under a divider for each train week', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    // Sat Aug 15 closes the week that opened Sun Aug 9; Sun Aug 16 opens the next.
    foreach (['2026-08-15', '2026-08-16', '2026-08-18'] as $date) {
        ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse($date))->create();
    }

    $component = Livewire::actingAs($user)->test('pages::conductors.index');

    $weeks = collect($component->instance()->weeks());

    expect($weeks->map(fn (array $week): string => $week['start']->toDateString())->all())->toBe(['2026-08-16', '2026-08-09'])
        ->and($weeks->map(fn (array $week): array => collect($week['days'])->map(fn (array $day): string => $day['date']->toDateString())->all())->all())
        ->toBe([['2026-08-18', '2026-08-16'], ['2026-08-15']]);

    $component->assertSeeInOrder(['Week of Aug 16', 'Sun Aug 16 – Sat Aug 22', 'Aug 18, 2026', 'Aug 16, 2026', 'Week of Aug 9', 'Aug 15, 2026']);
});

test('the history pages by day so a day is never split', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    foreach (range(0, 14) as $offset) {
        $day = CarbonImmutable::parse('2026-08-01')->addDays($offset);
        ConductorAssignment::factory()->for($team)->on($day)->create();
        ConductorAssignment::factory()->for($team)->on($day)->create();
    }

    $days = Livewire::actingAs($user)->test('pages::conductors.index')->instance()->days();

    expect($days->total())->toBe(15)
        ->and($days->count())->toBe(14)
        ->and($days->lastPage())->toBe(2);
});

test('a second conductor can only be added from the current train week onward', function () {
    // Wednesday; the current Train Week opened on Sunday Aug 16.
    $this->travelTo(CarbonImmutable::parse('2026-08-19 12:00:00', 'UTC'));

    $user = User::factory()->create();
    $team = $user->currentTeam;

    foreach (['2026-08-15', '2026-08-16', '2026-08-20'] as $date) {
        ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse($date))->create();
    }

    $full = CarbonImmutable::parse('2026-08-21');
    ConductorAssignment::factory()->for($team)->on($full)->create();
    ConductorAssignment::factory()->for($team)->on($full)->create();

    $canAdd = collect(Livewire::actingAs($user)->test('pages::conductors.index')->instance()->weeks())
        ->flatMap(fn (array $week): array => $week['days'])
        ->mapWithKeys(fn (array $day): array => [$day['date']->toDateString() => $day['canAddSecond']])
        ->all();

    expect($canAdd)->toBe([
        '2026-08-21' => false,
        '2026-08-20' => true,
        '2026-08-16' => true,
        '2026-08-15' => false,
    ]);
});

test('adding a second conductor opens the form on that day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-17 12:00:00', 'UTC'));

    $user = User::factory()->create();
    $team = $user->currentTeam;

    ConductorAssignment::factory()->for($team)->on(CarbonImmutable::parse('2026-08-20'))->create();

    Livewire::actingAs($user)
        ->test('pages::conductors.index')
        ->assertSeeHtml('data-test="conductor-add-second-button"')
        ->call('addAssignment', '2026-08-20')
        ->assertSet('assignedOn', '2026-08-20');
});
