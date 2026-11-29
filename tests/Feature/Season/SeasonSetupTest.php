<?php

use App\Enums\TeamRole;
use App\LastWar\Season\GameSeasonDetector;
use App\Models\GameAccount;
use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use Livewire\Livewire;

/**
 * @return array{0: User, 1: Team}
 */
function setupTeam(TeamRole $role = TeamRole::Admin): array
{
    $team = Team::factory()->create();
    GameAccount::factory()->for($team)->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->switchTeam($team);

    return [$user, $team];
}

function gameReportsSeason(?int $season): void
{
    test()->mock(GameSeasonDetector::class)->shouldReceive('forTeam')->andReturn($season);
}

test('members cannot open season setup', function () {
    [$user] = setupTeam(TeamRole::Member);
    gameReportsSeason(3);

    Livewire::actingAs($user)->test('pages::season.setup')->assertForbidden();
});

test('the wizard walks through each step and sets up the season', function () {
    [$user, $team] = setupTeam();
    gameReportsSeason(4);

    Livewire::actingAs($user)
        ->test('pages::season.setup')
        ->assertSee('The game reports Season 4 is running')
        ->assertSet('name', 'Season 4')
        ->assertSet('gameSeasonId', '4')
        ->assertSet('factionNames', [1 => 'Scarlet Legion', 2 => 'Golden Tribe'])
        ->assertSet('lossMain', '10')
        ->call('next')
        ->assertSet('step', 2)
        ->set('factionNames.1', 'Crimson Host')
        ->call('next')
        ->assertSet('step', 3)
        ->set('lossAncillary', '7.5')
        ->call('next')
        ->assertSet('step', 4)
        ->assertSee('Crimson Host')
        ->assertSee('10% main building, 7.5% per ancillary, up to 4 ancillaries (40% full wipe)')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('season.index', ['current_team' => $team->slug]));

    $season = $team->currentSeason();

    expect($season->game_season_id)->toBe(4)
        ->and($season->factions())->toBe([1 => 'Crimson Host', 2 => 'Golden Tribe'])
        ->and($season->rules()->ancillary)->toBe(0.075)
        ->and($season->rules()->main)->toBe(0.1);
});

test('each step checks its own fields before moving on', function () {
    [$user] = setupTeam();
    gameReportsSeason(null);

    Livewire::actingAs($user)
        ->test('pages::season.setup')
        ->assertSee('Leave the game season empty')
        ->assertSet('name', '')
        ->call('next')
        ->assertHasErrors('name')
        ->assertSet('step', 1)
        ->set('name', 'Spring war')
        ->call('next')
        ->set('factionNames.2', '')
        ->call('next')
        ->assertHasErrors('factionNames.2')
        ->assertSet('step', 2)
        ->set('factionNames.2', 'Golds')
        ->call('next')
        ->set('lossMain', '150')
        ->call('next')
        ->assertHasErrors('lossMain')
        ->assertSet('step', 3);
});

test('a new season starts from the last season’s names and rules', function () {
    [$user, $team] = setupTeam();
    Season::factory()->for($team)->create(['faction_names' => [1 => 'Reds', 2 => 'Golds'], 'loss_main' => 0.12]);
    gameReportsSeason(4);

    Livewire::actingAs($user)
        ->test('pages::season.setup')
        ->assertSet('factionNames', [1 => 'Reds', 2 => 'Golds'])
        ->assertSet('lossMain', '12')
        ->assertSet('gameSeasonId', '4');
});

test('a season already set up cannot be set up twice', function () {
    [$user, $team] = setupTeam();
    Season::factory()->for($team)->create(['game_season_id' => 3]);
    gameReportsSeason(3);

    Livewire::actingAs($user)
        ->test('pages::season.setup')
        ->set('step', 4)
        ->call('save')
        ->assertHasErrors('gameSeasonId')
        ->assertSet('step', 1);

    expect($team->seasons()->count())->toBe(1);
});

test('an existing season can be edited', function () {
    [$user, $team] = setupTeam();
    $season = Season::factory()->for($team)->create(['name' => 'Season 3', 'game_season_id' => 3]);
    gameReportsSeason(3);

    Livewire::withQueryParams(['season' => $season->id])
        ->actingAs($user)
        ->test('pages::season.setup')
        ->assertSee('Edit Season 3')
        ->assertSet('gameSeasonId', '3')
        ->set('name', 'Golden Realm')
        ->set('step', 4)
        ->call('save')
        ->assertHasNoErrors();

    expect($season->fresh()->name)->toBe('Golden Realm')
        ->and($team->seasons()->count())->toBe(1);
});

test('another team’s season cannot be edited', function () {
    [$user] = setupTeam();
    $other = Season::factory()->create();
    gameReportsSeason(3);

    Livewire::withQueryParams(['season' => $other->id])
        ->actingAs($user)
        ->test('pages::season.setup')
        ->assertNotFound();
});
