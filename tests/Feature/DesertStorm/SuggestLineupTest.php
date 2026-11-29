<?php

use App\Actions\DesertStorm\ResetDesertStormLineup;
use App\Actions\DesertStorm\SuggestDesertStormLineup;
use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\Team;

const LAST_FRIDAY = '2026-11-27';
const THIS_FRIDAY = '2026-12-04';

/**
 * Register players for a match: [uid => [heroPower, 'starter'|'sub']].
 *
 * @param  array<string, array{0: int, 1?: string}>  $players
 * @return array<string, DesertStormRegistrant>
 */
function registerPlayers(DesertStormMatch $match, array $players): array
{
    $registrants = [];

    foreach ($players as $uid => $spec) {
        [$power, $role] = [$spec[0], $spec[1] ?? 'starter'];

        $registrants[$uid] = DesertStormRegistrant::factory()->for($match, 'match')->create([
            'uid' => (string) $uid,
            'name' => "P{$uid}",
            'hero_power' => $power,
            'role' => $role,
        ]);
    }

    return $registrants;
}

/**
 * Give a match a lineup: [position => uid|null].
 *
 * @param  array<string, DesertStormRegistrant>  $registrants
 * @param  array<int, string|null>  $lineup
 */
function lineUp(DesertStormMatch $match, array $registrants, array $lineup): void
{
    foreach (range(1, DesertStormMatch::STARTER_SLOTS) as $position) {
        $uid = $lineup[$position] ?? null;

        $match->slots()->create([
            'position' => $position,
            'name' => "Job {$position}",
            'desert_storm_registrant_id' => $uid === null ? null : $registrants[$uid]->id,
        ]);
    }
}

/**
 * The suggested uid per position.
 *
 * @return array<int, string|null>
 */
function suggestedUids(DesertStormMatch $match): array
{
    $suggestion = app(SuggestDesertStormLineup::class)->handle($match);
    $uids = $match->registrants()->pluck('uid', 'id');

    return collect($suggestion['slots'])
        ->map(fn (array $slot) => $slot['registrant_id'] === null ? null : $uids->get($slot['registrant_id']))
        ->filter()
        ->all();
}

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->last = DesertStormMatch::factory()->for($this->team)->on(LAST_FRIDAY)->withResults()->create();
    $this->this = DesertStormMatch::factory()->for($this->team)->on(THIS_FRIDAY)->withRegistrants()->create();
});

it('keeps continuing starters in their slots and swaps leavers for newcomers by hero power', function () {
    // Last week: 1..4 in slots 1..4. This week: 1 and 3 continue, 2 and 4 drop out,
    // 5 and 6 join. Leaver 4 (90) outranks leaver 2 (60), and newcomer 6 (80)
    // outranks newcomer 5 (70), so 6 takes slot 4 and 5 takes slot 2.
    $old = registerPlayers($this->last, ['1' => [100], '2' => [60], '3' => [50], '4' => [90]]);
    lineUp($this->last, $old, [1 => '1', 2 => '2', 3 => '3', 4 => '4']);

    registerPlayers($this->this, ['1' => [100], '3' => [50], '5' => [70], '6' => [80], '2' => [60, 'sub']]);

    expect(suggestedUids($this->this))->toBe([1 => '1', 2 => '5', 3 => '3', 4 => '6']);
});

it('ranks a leaver who registered again by this week\'s hero power', function () {
    // Leaver 2 was weaker last week (10) but is now a sub at 95, so their slot now
    // outranks leaver 4's (90) and goes to the strongest newcomer.
    $old = registerPlayers($this->last, ['1' => [100], '2' => [10], '4' => [90]]);
    lineUp($this->last, $old, [1 => '1', 2 => '2', 3 => '4']);

    registerPlayers($this->this, ['1' => [100], '2' => [95, 'sub'], '5' => [70], '6' => [80]]);

    expect(suggestedUids($this->this))->toBe([1 => '1', 2 => '6', 3 => '5']);
});

it('ranks a slot left empty last week below every leaver', function () {
    $old = registerPlayers($this->last, ['1' => [100], '2' => [5]]);
    lineUp($this->last, $old, [1 => '1', 2 => '2']);

    registerPlayers($this->this, ['1' => [100], '5' => [70], '6' => [80]]);

    // Slot 2 (leaver at 5) outranks empty slot 3, so the stronger newcomer takes slot 2.
    expect(suggestedUids($this->this))->toBe([1 => '1', 2 => '6', 3 => '5']);
});

it('reports starters left over once every slot is filled', function () {
    $old = registerPlayers($this->last, collect(range(1, 20))->mapWithKeys(fn ($i) => [(string) $i => [100 + $i]])->all());
    lineUp($this->last, $old, collect(range(1, 20))->mapWithKeys(fn ($i) => [$i => (string) $i])->all());

    registerPlayers($this->this, [
        ...collect(range(1, 20))->mapWithKeys(fn ($i) => [(string) $i => [100 + $i]])->all(),
        '99' => [1],
    ]);

    $suggestion = app(SuggestDesertStormLineup::class)->handle($this->this);

    expect($suggestion['unplaced'])->toBe([$this->this->registrants()->where('uid', '99')->value('id')]);
});

it('fills slots strongest first when there is no earlier lineup', function () {
    $this->last->delete();

    registerPlayers($this->this, ['1' => [10], '2' => [30], '3' => [20], '4' => [99, 'sub']]);

    $suggestion = app(SuggestDesertStormLineup::class)->handle($this->this);

    expect(suggestedUids($this->this))->toBe([1 => '2', 2 => '3', 3 => '1'])
        ->and($suggestion['slots'][1]['name'])->toBe('Slot 1')
        ->and($suggestion['slots'][20]['name'])->toBe('Slot 20');
});

it('carries slot names over from last week', function () {
    $old = registerPlayers($this->last, ['1' => [100]]);
    lineUp($this->last, $old, [1 => '1']);

    registerPlayers($this->this, ['1' => [100]]);

    expect(app(SuggestDesertStormLineup::class)->handle($this->this)['slots'][7]['name'])->toBe('Job 7');
});

it('only builds on the same squad\'s lineup', function () {
    $otherSquad = DesertStormMatch::factory()->for($this->team)->on(LAST_FRIDAY)->squad(DesertStormSquad::B)->create();
    $old = registerPlayers($otherSquad, ['1' => [100]]);
    lineUp($otherSquad, $old, [5 => '1']);
    $this->last->delete();

    registerPlayers($this->this, ['1' => [100]]);

    expect(suggestedUids($this->this))->toBe([1 => '1']);
});

it('resets the players but keeps this week\'s slot names', function () {
    $this->last->delete();
    $players = registerPlayers($this->this, ['1' => [10], '2' => [30]]);
    lineUp($this->this, $players, [1 => '1', 2 => '2']);
    $this->this->slots()->where('position', 1)->update(['name' => 'Oil Refinery']);

    app(ResetDesertStormLineup::class)->handle($this->this);

    $slots = $this->this->slots()->get()->keyBy('position');

    expect($slots[1]->name)->toBe('Oil Refinery')
        ->and($slots[1]->desert_storm_registrant_id)->toBe($players['2']->id)
        ->and($slots[2]->desert_storm_registrant_id)->toBe($players['1']->id);
});
