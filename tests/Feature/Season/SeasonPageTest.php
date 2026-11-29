<?php

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\TeamRole;
use App\Jobs\Imports\FetchSeasonSnapshot;
use App\LastWar\Game\SeasonReader;
use App\LastWar\Season\SeasonStandingsBuilder;
use App\Models\GameAccount;
use App\Models\Import;
use App\Models\Season;
use App\Models\SeasonSnapshot;
use App\Models\Team;
use App\Models\User;
use Database\Factories\SeasonSnapshotFactory;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * A team for RACS with a bound game account and a season set up, and a user holding
 * the given role on it.
 *
 * @return array{0: User, 1: Team}
 */
function spiceTeam(TeamRole $role = TeamRole::Owner, bool $withSeason = true): array
{
    $team = Team::factory()->create(['alliance_id' => 'ours']);
    GameAccount::factory()->for($team)->create();

    if ($withSeason) {
        Season::factory()->for($team)->create();
    }

    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->switchTeam($team);

    return [$user, $team];
}

/**
 * Fifteen alliances a side, with RACS 13th in Scarlet Legion so it sits in the 11-20 tier.
 */
function spiceSnapshot(Team $team, array $attributes = []): SeasonSnapshot
{
    $alliances = [];

    foreach ([1, 2] as $faction) {
        foreach (range(1, 15) as $rank) {
            $alliances[] = SeasonSnapshotFactory::alliance([
                'alliance_id' => "f{$faction}-{$rank}",
                'abbr' => "F{$faction}R{$rank}",
                'faction' => $faction,
                'matchup_rank' => $rank,
                'spice' => 1_000_000 * (20 - $rank),
            ]);
        }
    }

    $alliances[12] = SeasonSnapshotFactory::alliance([
        'alliance_id' => 'ours', 'abbr' => 'RACS', 'faction' => 1, 'matchup_rank' => 13, 'spice' => 6_000_000, 'ancillaries' => 4,
    ]);

    return SeasonSnapshot::factory()->for($team)->for($team->currentSeason())->create(['alliances' => $alliances, ...$attributes]);
}

test('the spice page is behind team membership', function () {
    [$user] = spiceTeam(TeamRole::Member);

    $this->actingAs($user)
        ->get(route('season.index', ['current_team' => Team::factory()->create()->slug]))
        ->assertForbidden();
});

test('team members can view the spice page', function () {
    [$user, $team] = spiceTeam(TeamRole::Member);
    spiceSnapshot($team);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->assertSee('Scarlet Legion')
        ->assertSee('Golden Tribe')
        ->assertSee('Our faction')
        ->assertSee('logs out anyone playing on that account')
        ->assertSee('Between seasons the game has nothing to read')
        ->assertDontSee('Refresh from game');
});

test('the tier our alliance is in opens on both factions', function () {
    [$user, $team] = spiceTeam();
    spiceSnapshot($team);

    $page = Livewire::actingAs($user)->test('pages::season.index');

    expect($page->instance()->openTier)->toBe(1)
        ->and($page->instance()->factions->pluck('ours')->all())->toBe([true, false])
        ->and($page->instance()->factions->first()['tiers'][1]['alliances']->pluck('abbr'))->toContain('RACS');
});

test('admins can start a refresh, and only one runs at a time', function () {
    Queue::fake();
    [$user, $team] = spiceTeam(TeamRole::Admin);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->call('refresh')
        ->assertHasNoErrors()
        ->assertSee('Reading the season from the game')
        ->call('refresh')
        ->assertHasErrors('refresh');

    expect($team->imports()->where('type', ImportType::SeasonSnapshot)->count())->toBe(1);
    Queue::assertPushed(FetchSeasonSnapshot::class, 1);
});

test('members cannot start a refresh', function () {
    Queue::fake();
    [$user] = spiceTeam(TeamRole::Member);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->call('refresh')
        ->assertForbidden();

    Queue::assertNothingPushed();
});

test('a refresh stuck running long enough no longer blocks a new one', function () {
    Queue::fake();
    [$user, $team] = spiceTeam();
    $stuck = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);
    $stuck->forceFill(['created_at' => now()->subMinutes(15)])->save();

    Livewire::actingAs($user)->test('pages::season.index')->call('refresh')->assertHasNoErrors();

    Queue::assertPushed(FetchSeasonSnapshot::class, 1);
});

test('polling announces the refresh once it finishes', function () {
    [$user, $team] = spiceTeam();
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $page = Livewire::actingAs($user)->test('pages::season.index')
        ->assertSet('watchingImportId', $import->id)
        ->assertSee('Reading the season from the game');

    $import->markCompleted();
    spiceSnapshot($team, ['import_id' => $import->id]);

    $page->call('checkRefresh')
        ->assertSet('watchingImportId', null)
        ->assertDispatched('toast-show')
        ->assertDontSee('Reading the season from the game')
        ->assertSee('RACS');
});

test('an off-season refresh says no season is running', function () {
    [$user, $team] = spiceTeam();
    Import::factory()->for($team)->for($user, 'creator')->create([
        'type' => ImportType::SeasonSnapshot,
        'status' => ImportStatus::Completed,
        'results' => ['off_season' => true],
    ]);

    Livewire::actingAs($user)->test('pages::season.index')->assertSee('No season is running');
});

test('the full wipe loss opens a breakdown of every building combination', function () {
    [$user, $team] = spiceTeam();
    spiceSnapshot($team);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->assertSee('1,800,000')
        ->call('showLosses', 'ours')
        ->assertSet('selectedAllianceId', 'ours')
        ->assertSee('RACS spice at risk')
        ->assertSee('Main destroyed')
        ->assertSee('1,500,000');
});

test('the standings download as a csv', function () {
    [$user, $team] = spiceTeam(TeamRole::Member);
    spiceSnapshot($team);

    $page = Livewire::actingAs($user)->test('pages::season.index')->call('download');

    $page->assertFileDownloaded();
    $csv = base64_decode($page->effects['download']['content']);
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", $csv)));
    $header = array_shift($rows);
    $racs = array_combine($header, collect($rows)->first(fn (array $row): bool => in_array('RACS', $row, true)));

    expect($rows)->toHaveCount(30)
        ->and($racs)->toMatchArray([
            'faction' => 'Scarlet Legion',
            'our_faction' => 'yes',
            'tier' => '11–20',
            'full_wipe_loss' => '1800000',
            'loss_main_destroyed_0_ancillaries' => '600000',
            'loss_main_held_4_ancillaries' => '1200000',
            'season' => 'Season 3',
            'production_per_hour' => '4200',
            'production_measured' => 'yes',
            'overall_rank' => '26',
        ]);
});

test('each alliance shows its place by spice across both factions', function () {
    [$user, $team] = spiceTeam(TeamRole::Member);
    $snapshot = spiceSnapshot($team);

    // Both factions run 19M down to 5M in step; RACS's 6M sits below 25 of them.
    expect($snapshot->standings()->pluck('overallRank', 'abbr')->only(['F1R1', 'F2R1', 'F1R2', 'RACS'])->all())
        ->toBe(['F1R1' => 1, 'F1R2' => 3, 'RACS' => 26, 'F2R1' => 1]);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->assertSeeInOrder(['data-test="spice-overall-RACS"', '26'], false);
});

test('alliances without spice are left out of the overall ranking', function () {
    [, $team] = spiceTeam();
    $snapshot = SeasonSnapshot::factory()->for($team)->for($team->currentSeason())->create(['alliances' => [
        SeasonSnapshotFactory::alliance(['alliance_id' => 'a', 'abbr' => 'A', 'spice' => 3_000_000]),
        SeasonSnapshotFactory::alliance(['alliance_id' => 'b', 'abbr' => 'B', 'faction' => 2, 'spice' => null]),
        SeasonSnapshotFactory::alliance(['alliance_id' => 'c', 'abbr' => 'C', 'faction' => 2, 'matchup_rank' => 2, 'spice' => 5_000_000]),
    ]]);

    expect($snapshot->standings()->pluck('overallRank', 'abbr')->all())->toBe(['A' => 2, 'B' => null, 'C' => 1]);
});

test('the refresh job stores the standings it reads', function () {
    [$user, $team] = spiceTeam();
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $this->mock(SeasonReader::class)->shouldReceive('snapshot')
        ->withArgs(fn ($account, $pause, $onRead, $readHistory, $since) => $readHistory === false && $since === null)
        ->andReturn(['game_season_id' => 3, 'round' => 7, 'server_ids' => [1919], 'reads' => []]);
    $this->mock(SeasonStandingsBuilder::class)->shouldReceive('build')->andReturn([
        'round' => 7, 'ended' => false, 'our_faction' => 1, 'factions' => [1 => 'Scarlet Legion', 2 => 'Golden Tribe'],
        'server_ids' => [1919], 'failed_reads' => [], 'observed_since' => null,
        'alliances' => [SeasonSnapshotFactory::alliance(['alliance_id' => 'ours'])],
    ]);

    (new FetchSeasonSnapshot($import))->handle();

    $snapshot = $team->seasonSnapshots()->sole();

    expect($snapshot->import_id)->toBe($import->id)
        ->and($snapshot->round)->toBe(7)
        ->and($import->fresh()->results)->toMatchArray(['season_snapshot_id' => $snapshot->id, 'alliances' => 1]);
});

test('the refresh job reads history since the previous snapshot and records an off-season', function () {
    [$user, $team] = spiceTeam();
    $previous = spiceSnapshot($team, ['taken_at' => now()->subDay()]);
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $this->mock(SeasonReader::class)->shouldReceive('snapshot')
        ->withArgs(fn ($account, $pause, $onRead, $readHistory, $since) => $readHistory === true && $since->equalTo($previous->taken_at))
        ->andReturn(['round' => null, 'server_ids' => [1919], 'reads' => []]);

    (new FetchSeasonSnapshot($import))->handle();

    expect($team->seasonSnapshots()->count())->toBe(1)
        ->and($import->fresh()->results)->toMatchArray(['off_season' => true]);
});

test('the spice page renders in the app layout with its sidebar link', function () {
    [$user, $team] = spiceTeam(TeamRole::Member);
    spiceSnapshot($team);

    $this->actingAs($user)
        ->get(route('season.index', ['current_team' => $team->slug]))
        ->assertOk()
        ->assertSee(route('season.index', ['current_team' => $team->slug]))
        ->assertSee('RACS');
});

test('the page asks for the season to be set up before refreshing', function () {
    Queue::fake();
    [$owner, $team] = spiceTeam(withSeason: false);
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->switchTeam($team);

    Livewire::actingAs($owner)
        ->test('pages::season.index')
        ->assertSee('Set up the season first')
        ->assertSee('Set up season')
        ->call('refresh')
        ->assertHasErrors('refresh');

    Livewire::actingAs($member)
        ->test('pages::season.index')
        ->assertSee('An admin or the owner needs to set up the season');

    Queue::assertNothingPushed();
});

test('production shows once measured, and marks a carried rate', function () {
    [$user, $team] = spiceTeam();
    $snapshot = spiceSnapshot($team);
    $alliances = $snapshot->alliances;
    $alliances[0] = [...$alliances[0], 'production_rate' => null, 'production_measured' => false];
    $alliances[12] = [...$alliances[12], 'production_rate' => 5_863, 'production_measured' => false];
    $snapshot->update(['alliances' => $alliances]);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->assertSee('5,863*')
        ->assertSee('Measured from the second refresh of the season on');
});

test('a refresh that finds a new season asks for it to be set up', function () {
    [$user, $team] = spiceTeam();
    spiceSnapshot($team);
    Import::factory()->for($team)->for($user, 'creator')->create([
        'type' => ImportType::SeasonSnapshot,
        'status' => ImportStatus::Completed,
        'results' => ['new_season' => true, 'game_season_id' => 4],
    ]);

    Livewire::actingAs($user)
        ->test('pages::season.index')
        ->assertSee('A new season has started')
        ->assertSee('The game reports Season 4, but Season 3 is set up')
        ->assertSee('Set up new season')
        ->assertSee('RACS');
});

test('the refresh job stops when the game has moved on to a season not set up', function () {
    [$user, $team] = spiceTeam();
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $this->mock(SeasonReader::class)->shouldReceive('snapshot')->andReturn(['game_season_id' => 4, 'round' => 1, 'server_ids' => [1919], 'reads' => []]);
    $this->mock(SeasonStandingsBuilder::class)->shouldNotReceive('build');

    (new FetchSeasonSnapshot($import))->handle();

    expect($team->seasonSnapshots()->count())->toBe(0)
        ->and($import->fresh()->results)->toMatchArray(['new_season' => true, 'game_season_id' => 4]);
});

test('the refresh job records the game season on a season set up without one', function () {
    [$user, $team] = spiceTeam(withSeason: false);
    $season = Season::factory()->for($team)->create(['game_season_id' => null]);
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $this->mock(SeasonReader::class)->shouldReceive('snapshot')->andReturn(['game_season_id' => 3, 'round' => 7, 'server_ids' => [1919], 'reads' => []]);
    $this->mock(SeasonStandingsBuilder::class)->shouldReceive('build')->andReturn([
        'round' => 7, 'ended' => false, 'our_faction' => 1, 'factions' => [1 => 'Scarlet Legion', 2 => 'Golden Tribe'],
        'server_ids' => [1919], 'failed_reads' => [], 'observed_since' => null,
        'alliances' => [SeasonSnapshotFactory::alliance(['alliance_id' => 'ours'])],
    ]);

    (new FetchSeasonSnapshot($import))->handle();

    expect($season->fresh()->game_season_id)->toBe(3)
        ->and($season->snapshots()->count())->toBe(1);
});

test('the refresh job treats game season 0 as the off-season', function () {
    [$user, $team] = spiceTeam();
    $import = Import::factory()->for($team)->for($user, 'creator')->create(['type' => ImportType::SeasonSnapshot, 'status' => ImportStatus::Processing]);

    $this->mock(SeasonReader::class)->shouldReceive('snapshot')->andReturn(['game_season_id' => 0, 'round' => null, 'server_ids' => [1919], 'reads' => []]);
    $this->mock(SeasonStandingsBuilder::class)->shouldNotReceive('build');

    (new FetchSeasonSnapshot($import))->handle();

    expect($import->fresh()->results)->toMatchArray(['off_season' => true]);
});
