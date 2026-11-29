<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Livewire\Livewire;

function roleIn(Team $team, User $user): ?TeamRole
{
    return $team->memberships()->where('user_id', $user->id)->first()?->role;
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create(['name' => 'New Boss']);
    $this->team = Team::factory()->create();

    $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
    $this->team->members()->attach($this->admin, ['role' => TeamRole::Admin->value]);
    $this->team->members()->attach($this->member, ['role' => TeamRole::Member->value]);
});

function transferModal(Team $team, User $to)
{
    return Livewire::test('pages::teams.transfer-ownership-modal', [
        'team' => $team,
        'memberId' => $to->id,
        'memberName' => $to->name,
        'modalName' => 'transfer-ownership-'.$to->id,
    ]);
}

test('the owner can transfer ownership and becomes an admin', function () {
    $this->actingAs($this->owner);

    transferModal($this->team, $this->member)
        ->call('transferOwnership')
        ->assertHasNoErrors()
        ->assertRedirect(route('teams.edit', ['team' => $this->team->slug]));

    expect(roleIn($this->team, $this->member))->toBe(TeamRole::Owner)
        ->and(roleIn($this->team, $this->owner))->toBe(TeamRole::Admin)
        ->and($this->team->memberships()->where('role', TeamRole::Owner)->count())->toBe(1);
});

test('admins cannot transfer ownership', function () {
    $this->actingAs($this->admin);

    transferModal($this->team, $this->admin)
        ->call('transferOwnership')
        ->assertForbidden();

    expect(roleIn($this->team, $this->owner))->toBe(TeamRole::Owner);
});

test('ownership cannot go to someone outside the team', function () {
    $outsider = User::factory()->create();

    $this->actingAs($this->owner);

    transferModal($this->team, $outsider)
        ->call('transferOwnership')
        ->assertHasErrors('newOwner');

    expect(roleIn($this->team, $this->owner))->toBe(TeamRole::Owner)
        ->and(roleIn($this->team, $outsider))->toBeNull();
});

test('personal teams cannot be transferred', function () {
    $personalTeam = $this->owner->personalTeam();
    $personalTeam->members()->attach($this->member, ['role' => TeamRole::Member->value]);

    $this->actingAs($this->owner);

    transferModal($personalTeam, $this->member)
        ->call('transferOwnership')
        ->assertForbidden();
});

test('the owner sees a make owner option on the team page', function () {
    $this->actingAs($this->owner)
        ->get(route('teams.edit', ['team' => $this->team->slug]))
        ->assertOk()
        ->assertSee('data-test="member-transfer-ownership"', escape: false);
});

test('the role picker cannot promote anyone to owner', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::teams.edit', ['team' => $this->team])
        ->call('updateMember', $this->member->id, TeamRole::Owner->value)
        ->assertHasErrors('role');

    expect(roleIn($this->team, $this->member))->toBe(TeamRole::Member);
});

test('the role picker cannot demote the owner', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::teams.edit', ['team' => $this->team])
        ->call('updateMember', $this->owner->id, TeamRole::Member->value)
        ->assertForbidden();

    expect(roleIn($this->team, $this->owner))->toBe(TeamRole::Owner);
});

test('invitations cannot grant the owner role', function () {
    $this->actingAs($this->admin);

    Livewire::test('pages::teams.invite-member-modal', ['team' => $this->team])
        ->set('inviteEmail', 'alt@example.com')
        ->set('inviteRole', TeamRole::Owner->value)
        ->call('createInvitation')
        ->assertHasErrors('inviteRole');

    expect(TeamInvitation::where('email', 'alt@example.com')->exists())->toBeFalse();
});
