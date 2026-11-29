<?php

use App\Enums\DesertStormSquad;
use App\Enums\ImportType;
use App\Jobs\Imports\FetchDesertStormRegistrants;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\GameAccount;
use App\Models\Import;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

// Thursday 2026-12-03, after the registrant sync: the upcoming match is Friday
// 2026-12-04 and last week's was Friday 2026-11-27.
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00', 'UTC'));

    $this->user = User::factory()->create();
    $this->team = $this->user->currentTeam;
});

/**
 * @param  array<string, array{0: int, 1?: string, 2?: bool|null}>  $players  uid => [heroPower, role, played]
 * @return array<string, DesertStormRegistrant>
 */
function dsPagePlayers(DesertStormMatch $match, array $players): array
{
    $registrants = [];

    foreach ($players as $uid => $spec) {
        $registrants[$uid] = DesertStormRegistrant::factory()->for($match, 'match')->create([
            'uid' => (string) $uid,
            'name' => "Player {$uid}",
            'hero_power' => $spec[0],
            'role' => $spec[1] ?? 'starter',
            'played' => $spec[2] ?? null,
            'score' => ($spec[2] ?? null) ? 1_000 : null,
        ]);
    }

    return $registrants;
}

function dsPageLineup(DesertStormMatch $match, array $registrants, array $uids): void
{
    foreach (range(1, DesertStormMatch::STARTER_SLOTS) as $position) {
        $uid = $uids[$position] ?? null;

        $match->slots()->create([
            'position' => $position,
            'name' => "Job {$position}",
            'desert_storm_registrant_id' => $uid === null ? null : $registrants[$uid]->id,
        ]);
    }
}

function dsPageWeek(Team $team): array
{
    $last = DesertStormMatch::factory()->for($team)->on('2026-11-27')->withResults()->create();
    $old = dsPagePlayers($last, [
        '1' => [100, 'starter', true],
        '2' => [60, 'starter', false],
        '3' => [50, 'sub', true],
        '4' => [40, 'sub', false],
    ]);
    dsPageLineup($last, $old, [1 => '1', 2 => '2']);

    $this_ = DesertStormMatch::factory()->for($team)->on('2026-12-04')->withRegistrants()->create();
    $new = dsPagePlayers($this_, [
        '1' => [100],
        '3' => [55],
        '2' => [60, 'sub'],
        '5' => [70],
    ]);

    return [$last, $this_, $old, $new];
}

test('guests are redirected', function () {
    $this->get(route('desert-storm.index', ['current_team' => $this->team]))->assertRedirect(route('login'));
});

test('the page loads with nothing on record', function () {
    $this->actingAs($this->user)
        ->get(route('desert-storm.index'))
        ->assertOk()
        ->assertSee('No earlier match on record for Team A.')
        ->assertSee('Registrants are read from the game on Thursday');
});

test('opening the week seeds the suggested lineup from last week', function () {
    [, $match, , $new] = dsPageWeek($this->team);

    // Starter 1 keeps slot 1; leaver 2 (60) gives slot 2 to the strongest newcomer, 5 (70).
    // Newcomer 3 takes empty slot 3, the highest open slot.
    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->assertSet('matchOn', '2026-12-04')
        ->assertSet('players.1', $new['1']->id)
        ->assertSet('players.2', $new['5']->id)
        ->assertSet('players.3', $new['3']->id)
        ->assertSet('names.2', 'Job 2');

    expect($match->slots()->count())->toBe(20);
});

test('it flags misses, role changes, newcomers and no-shows', function () {
    dsPageWeek($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->assertSeeInOrder(['Job 2', 'Player 2', 'Missed'])
        ->assertSee('Subbed in')
        ->assertSee('Sub → Starter')
        ->assertSee('Starter → Sub')
        ->assertSee('Missed last week')
        ->assertSee('New')
        ->assertSeeHtml('data-test="ds-not-signed-up"')
        ->assertSee('Player 4 · Sub · missed');
});

test('starter slots show names without position numbers', function () {
    dsPageWeek($this->team);

    $html = Livewire::actingAs($this->user)->test('pages::desert-storm.index')->html();

    expect($html)
        ->toContain('data-test="ds-previous-slot"')
        ->toContain('data-test="ds-slot"')
        ->not->toMatch('/data-test="ds-previous-slot">\s*<span[^>]*>\s*\d+\s*<\/span>/')
        ->not->toMatch('/data-test="ds-slot">\s*<div[^>]*>\s*<span[^>]*>\s*\d+\s*<\/span>/');
});

test('a starter who moved squads is not new', function () {
    $last = DesertStormMatch::factory()->for($this->team)->on('2026-11-27')->squad(DesertStormSquad::B)->withResults()->create();
    dsPagePlayers($last, ['7' => [10, 'starter', true]]);

    $match = DesertStormMatch::factory()->for($this->team)->on('2026-12-04')->withRegistrants()->create();
    $new = dsPagePlayers($match, ['7' => [10]]);

    expect(Livewire::actingAs($this->user)->test('pages::desert-storm.index')->instance()->planBadges($new['7']))
        ->toBe([['label' => 'From Team B', 'color' => 'zinc']]);
});

test('it counts misses over the last four matches', function () {
    foreach (['2026-11-06', '2026-11-13', '2026-11-20'] as $date) {
        $match = DesertStormMatch::factory()->for($this->team)->on($date)->withResults()->create();
        dsPagePlayers($match, ['9' => [10, 'starter', $date === '2026-11-13']]);
    }

    $last = DesertStormMatch::factory()->for($this->team)->on('2026-11-27')->withResults()->create();
    dsPagePlayers($last, ['9' => [10, 'starter', false]]);

    $match = DesertStormMatch::factory()->for($this->team)->on('2026-12-04')->withRegistrants()->create();
    $new = dsPagePlayers($match, ['9' => [10]]);

    expect(Livewire::actingAs($this->user)->test('pages::desert-storm.index')->instance()->planBadges($new['9']))
        ->toBe([
            ['label' => 'Missed last week', 'color' => 'red'],
            ['label' => 'Missed 3 of last 4', 'color' => 'red'],
        ]);
});

test('slot names and players save as they change', function () {
    [, $match, , $new] = dsPageWeek($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->set('names.1', '  Oil Refinery  ')
        ->set('names.2', '')
        ->set('players.3', null)
        ->set('players.4', $new['3']->id)
        ->assertSet('players.4', $new['3']->id);

    $slots = $match->slots()->get()->keyBy('position');

    expect($slots[1]->name)->toBe('Oil Refinery')
        ->and($slots[2]->name)->toBe('Slot 2')
        ->and($slots[3]->desert_storm_registrant_id)->toBeNull()
        ->and($slots[4]->desert_storm_registrant_id)->toBe($new['3']->id);
});

test('a starter cannot hold two slots and subs cannot be placed', function () {
    [, $match, , $new] = dsPageWeek($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->set('players.5', $new['1']->id)
        ->assertSet('players.5', null)
        ->set('players.6', $new['2']->id)
        ->assertSet('players.6', null)
        ->set('players.1', null)
        ->assertSet('players.1', null)
        ->set('players.7', $new['1']->id)
        ->assertSet('players.7', $new['1']->id);

    $slots = $match->slots()->get()->keyBy('position');

    expect($slots[1]->desert_storm_registrant_id)->toBeNull()
        ->and($slots[5]->desert_storm_registrant_id)->toBeNull()
        ->and($slots[7]->desert_storm_registrant_id)->toBe($new['1']->id);
});

test('unplaced starters are listed and reset puts the suggestion back', function () {
    [, $match, , $new] = dsPageWeek($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->set('players.2', null)
        ->assertSeeHtml('data-test="ds-unplaced"')
        ->call('resetToSuggestion')
        ->assertSet('players.2', $new['5']->id)
        ->assertDontSeeHtml('data-test="ds-unplaced"');
});

test('the lineup copies as plain text', function () {
    dsPageWeek($this->team);

    $text = Livewire::actingAs($this->user)->test('pages::desert-storm.index')->instance()->lineupText();

    expect($text)->toStartWith("Team A — Fri Dec 4\nJob 1 — Player 1\nJob 2 — Player 5\nJob 3 — Player 3\nJob 4 — (open)")
        ->and($text)->toEndWith('Subs: Player 2');
});

test('the squad and week can be switched', function () {
    dsPageWeek($this->team);
    $b = DesertStormMatch::factory()->for($this->team)->on('2026-12-04')->squad(DesertStormSquad::B)->withRegistrants()->create();
    dsPagePlayers($b, ['50' => [1]]);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->set('squad', 'b')
        ->assertSet('names.1', 'Slot 1')
        ->assertSee('Player 50')
        ->assertSee('No earlier match on record for Team B.')
        ->set('squad', 'a')
        ->set('matchOn', '2026-11-27')
        ->assertSet('names.1', 'Job 1')
        ->assertSee('No earlier match on record for Team A.');
});

test('sync buttons queue an import when the team can sync', function () {
    Queue::fake();
    $this->team->update(['alliance_id' => str_repeat('a', 32)]);
    GameAccount::factory()->for($this->team)->create();

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->call('syncRegistrants')
        ->call('syncRegistrants');

    $import = Import::sole();

    expect($import->type)->toBe(ImportType::DesertStormRegistrants)
        ->and($import->payload['match_on'])->toBe('2026-12-04')
        ->and($import->user_id)->toBe($this->user->id);

    Queue::assertPushed(FetchDesertStormRegistrants::class, 1);
});

test('sync buttons are refused without a bound game account', function () {
    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->assertSeeHtml('data-test="ds-cannot-sync"')
        ->call('syncResults');

    expect(Import::count())->toBe(0);
});
