<?php

use App\Actions\DesertStorm\DrawLineupOnPoster;
use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00', 'UTC'));

    $this->user = User::factory()->create();
    $this->team = $this->user->currentTeam;
});

/**
 * A squad's upcoming match with the given slots, each [slot name, player name or null].
 *
 * @param  list<array{0: string, 1: string|null}>  $slots
 */
function lineupMatch(Team $team, DesertStormSquad $squad, array $slots): DesertStormMatch
{
    $match = DesertStormMatch::factory()->for($team)->squad($squad)->on('2026-12-04')->withRegistrants()->create();

    foreach ($slots as $index => [$slotName, $playerName]) {
        $registrant = $playerName === null ? null : DesertStormRegistrant::factory()->for($match, 'match')->create(['name' => $playerName]);

        $match->slots()->create([
            'position' => $index + 1,
            'name' => $slotName,
            'desert_storm_registrant_id' => $registrant?->id,
        ]);
    }

    return $match;
}

function lineupImageUrl(Team $team, DesertStormMatch $match, array $query = []): string
{
    return route('desert-storm.lineup-image', ['current_team' => $team, 'desertStormMatch' => $match, ...$query]);
}

test('the lineup groups placed starters by slot name and leaves open slots out', function () {
    $match = lineupMatch($this->team, DesertStormSquad::A, [
        ['Hospital Top', 'jefflt67'],
        ['Hospital Top', 'DMT 영역'],
        ['Info Center', null],
        ['Attack', 'SơnSáu'],
    ]);

    expect($match->lineupGroups())->toBe([
        'Hospital Top' => ['jefflt67', 'DMT 영역'],
        'Attack' => ['SơnSáu'],
    ]);
});

test('the lineup lists subs strongest first', function () {
    $match = lineupMatch($this->team, DesertStormSquad::A, [['Attack', 'Prodin']]);
    DesertStormRegistrant::factory()->for($match, 'match')->sub()->create(['name' => 'Weaker', 'hero_power' => 10_000_000]);
    DesertStormRegistrant::factory()->for($match, 'match')->sub()->create(['name' => 'Stronger', 'hero_power' => 90_000_000]);

    expect($match->lineupSubs())->toBe(['Stronger', 'Weaker']);
});

test('each squad has its own poster', function (DesertStormSquad $squad) {
    expect($squad->posterPath())->toBeFile()
        ->and(getimagesize($squad->posterPath())['mime'])->toBe('image/png');
})->with(DesertStormSquad::cases());

test('the lineup is drawn onto a poster the size of the art', function (DesertStormSquad $squad) {
    $match = lineupMatch($this->team, $squad, [['Attack', 'Prodin'], ['Attack', 'DMT 영역'], ['Info Center', 'SơnSáu']]);

    $png = app(DrawLineupOnPoster::class)->handle($match);

    expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe(array_slice(getimagesize($squad->posterPath()), 0, 2));
})->with(DesertStormSquad::cases());

test('subs make the poster taller without moving the lineup above them', function (DesertStormSquad $squad) {
    $match = lineupMatch($this->team, $squad, [['Attack', 'Prodin'], ['Info Center', 'SơnSáu']]);
    $without = imagecreatefromstring(app(DrawLineupOnPoster::class)->handle($match));

    DesertStormRegistrant::factory()->for($match, 'match')->sub()->count(12)->create();
    $with = imagecreatefromstring(app(DrawLineupOnPoster::class)->handle($match->fresh()));

    [$width, $height] = getimagesize($squad->posterPath());

    expect(imagesx($with))->toBe($width)
        ->and(imagesy($without))->toBe($height)
        ->and(imagesy($with))->toBeGreaterThan($height);

    $unchangedRows = (int) ($height / 2);

    for ($y = 0; $y < $unchangedRows; $y += 7) {
        for ($x = 0; $x < $width; $x += 11) {
            expect(imagecolorat($with, $x, $y))->toBe(imagecolorat($without, $x, $y));
        }
    }
})->with(DesertStormSquad::cases());

test('the image is served inline and as a download', function () {
    $match = lineupMatch($this->team, DesertStormSquad::B, [['Attack', 'Gezarth']]);

    $this->actingAs($this->user)->get(lineupImageUrl($this->team, $match))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'inline; filename="desert-storm-team-b-2026-12-04.png"');

    $this->actingAs($this->user)->get(lineupImageUrl($this->team, $match, ['download' => 1]))
        ->assertOk()
        ->assertDownload('desert-storm-team-b-2026-12-04.png');
});

test('there is no image for a lineup with nobody placed', function () {
    $match = lineupMatch($this->team, DesertStormSquad::A, [['Attack', null]]);

    $this->actingAs($this->user)->get(lineupImageUrl($this->team, $match))->assertNotFound();

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->assertDontSeeHtml('data-test="ds-image"');
});

test('another alliance cannot fetch the image', function () {
    $other = User::factory()->create();
    $match = lineupMatch($other->currentTeam, DesertStormSquad::A, [['Attack', 'Prodin']]);

    $this->actingAs($this->user)->get(lineupImageUrl($this->team, $match))->assertNotFound();
});

test('the page previews the image and offers a download', function () {
    $match = lineupMatch($this->team, DesertStormSquad::A, [['Attack', 'Prodin']]);

    Livewire::actingAs($this->user)
        ->test('pages::desert-storm.index')
        ->assertSeeHtml('data-test="ds-image"')
        ->assertSee('Download image')
        ->assertSeeHtml(e(lineupImageUrl($this->team, $match, ['download' => 1])));
});
