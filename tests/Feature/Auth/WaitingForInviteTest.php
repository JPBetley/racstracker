<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Livewire\Livewire;

test('a user without a team sees the waiting page after logging in', function () {
    $user = User::factory()->withoutTeam()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('waiting-for-invite', absolute: false));

    $this->get(route('waiting-for-invite'))
        ->assertOk()
        ->assertSee($user->email);
});

test('the waiting page sends users with a team to their dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('waiting-for-invite'))
        ->assertRedirect(route('dashboard', ['current_team' => $user->currentTeam->slug]));
});

test('team pages send a user without a team to the waiting page', function () {
    $team = Team::factory()->create();
    $user = User::factory()->withoutTeam()->create();
    $user->update(['current_team_id' => $team->id]);

    $this->actingAs($user)
        ->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertRedirect(route('waiting-for-invite'));
});

test('settings pages send a user without a team to the waiting page', function (string $routeName) {
    $user = User::factory()->withoutTeam()->create();

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertRedirect(route('waiting-for-invite'));
})->with(['profile.edit', 'appearance.edit', 'teams.index']);

test('a stale current team is repaired to one the user still belongs to', function () {
    $user = User::factory()->create();
    $personalTeam = $user->personalTeam();
    $user->update(['current_team_id' => Team::factory()->create()->id]);

    $this->actingAs($user->fresh())
        ->get(route('profile.edit'))
        ->assertOk();

    expect($user->fresh()->current_team_id)->toBe($personalTeam->id);
});

test('accepting an invitation takes a waiting user into the team', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $user = User::factory()->withoutTeam()->create(['email' => 'invited@example.com']);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'role' => TeamRole::Member,
        'invited_by' => $owner->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::teams.accept-invitation', ['invitation' => $invitation])
        ->assertRedirect(route('dashboard', ['current_team' => $team->slug]));

    $this->get(route('waiting-for-invite'))
        ->assertRedirect(route('dashboard', ['current_team' => $team->slug]));
});

test('removing a member from their only team clears their current team', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $member = User::factory()->withoutTeam()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->update(['current_team_id' => $team->id]);

    $this->actingAs($owner);

    Livewire::test('pages::teams.remove-member-modal', ['team' => $team])
        ->set('memberId', $member->id)
        ->call('removeMember')
        ->assertHasNoErrors();

    expect($member->fresh()->current_team_id)->toBeNull();
});

test('deleting a team clears the current team of members with no other team', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $owner->update(['current_team_id' => $team->id]);

    $member = User::factory()->withoutTeam()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->update(['current_team_id' => $team->id]);

    $this->actingAs($owner);

    Livewire::test('pages::teams.delete-team-modal', ['team' => $team])
        ->set('deleteName', $team->name)
        ->call('deleteTeam')
        ->assertHasNoErrors();

    expect($member->fresh()->current_team_id)->toBeNull()
        ->and($owner->fresh()->current_team_id)->toBe($owner->personalTeam()->id);
});
