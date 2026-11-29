<?php

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Imports\Workflows\GameVsScoreImportWorkflow;
use App\Imports\Workflows\RosterImportWorkflow;
use App\Imports\Workflows\SeasonSnapshotImportWorkflow;
use App\Imports\Workflows\VsScoreImportWorkflow;
use App\Jobs\Imports\ImportStep;
use App\Models\Import;

test('the roster type resolves to the roster workflow and its steps', function () {
    $workflow = ImportType::Roster->workflow();

    expect($workflow)->toBeInstanceOf(RosterImportWorkflow::class);

    $steps = $workflow->steps(new Import);

    expect($steps)->toHaveCount(1)
        ->and($steps[0])->toBeInstanceOf(ImportStep::class);
});

test('the vs scores type resolves to the vs score workflow and its steps', function () {
    $workflow = ImportType::VsScores->workflow();

    expect($workflow)->toBeInstanceOf(VsScoreImportWorkflow::class);

    $steps = $workflow->steps(new Import);

    expect($steps)->toHaveCount(1)
        ->and($steps[0])->toBeInstanceOf(ImportStep::class);
});

test('the game vs scores type fetches from the game then records the scores', function () {
    $workflow = ImportType::GameVsScores->workflow();

    expect($workflow)->toBeInstanceOf(GameVsScoreImportWorkflow::class)
        ->and($workflow->steps(new Import))->toHaveCount(2)
        ->and(ImportType::GameVsScores->label())->toBe('Game VS Scores');
});

test('the season snapshot type reads the season from the game in one step', function () {
    $workflow = ImportType::SeasonSnapshot->workflow();

    expect($workflow)->toBeInstanceOf(SeasonSnapshotImportWorkflow::class)
        ->and($workflow->steps(new Import))->toHaveCount(1)
        ->and(ImportType::SeasonSnapshot->label())->toBe('Season Spice');
});

test('the desert storm types each read from the game in one step', function (ImportType $type, string $label) {
    expect($type->workflow()->steps(new Import))->toHaveCount(1)
        ->and($type->label())->toBe($label);
})->with([
    'registrants' => [ImportType::DesertStormRegistrants, 'Desert Storm Registrants'],
    'results' => [ImportType::DesertStormResults, 'Desert Storm Results'],
]);

test('the vs scores type is labelled for display', function () {
    expect(ImportType::VsScores->label())->toBe('VS Scores');
});

test('import status exposes labels and badge colors', function () {
    expect(ImportStatus::Completed->label())->toBe('Completed')
        ->and(ImportStatus::Failed->color())->toBe('red')
        ->and(ImportStatus::Processing->color())->toBe('blue');
});
