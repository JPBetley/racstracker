<?php

namespace App\Enums;

use App\Imports\Contracts\ImportWorkflow;
use App\Imports\Workflows\AllianceRosterImportWorkflow;
use App\Imports\Workflows\DesertStormRegistrantsImportWorkflow;
use App\Imports\Workflows\DesertStormResultsImportWorkflow;
use App\Imports\Workflows\GameVsScoreImportWorkflow;
use App\Imports\Workflows\RosterImportWorkflow;
use App\Imports\Workflows\SeasonSnapshotImportWorkflow;
use App\Imports\Workflows\VsScoreImportWorkflow;

enum ImportType: string
{
    case Roster = 'roster';
    case AllianceRoster = 'alliance_roster';
    case VsScores = 'vs_scores';
    case GameVsScores = 'game_vs_scores';
    case SeasonSnapshot = 'season_snapshot';
    case DesertStormRegistrants = 'desert_storm_registrants';
    case DesertStormResults = 'desert_storm_results';

    /**
     * Get the display label for the import type.
     */
    public function label(): string
    {
        return match ($this) {
            self::Roster => 'Roster',
            self::AllianceRoster => 'Alliance Roster',
            self::VsScores => 'VS Scores',
            self::GameVsScores => 'Game VS Scores',
            self::SeasonSnapshot => 'Season Spice',
            self::DesertStormRegistrants => 'Desert Storm Registrants',
            self::DesertStormResults => 'Desert Storm Results',
        };
    }

    /**
     * Resolve the workflow that drives this import type.
     */
    public function workflow(): ImportWorkflow
    {
        return match ($this) {
            self::Roster => new RosterImportWorkflow,
            self::AllianceRoster => new AllianceRosterImportWorkflow,
            self::VsScores => new VsScoreImportWorkflow,
            self::GameVsScores => new GameVsScoreImportWorkflow,
            self::SeasonSnapshot => new SeasonSnapshotImportWorkflow,
            self::DesertStormRegistrants => new DesertStormRegistrantsImportWorkflow,
            self::DesertStormResults => new DesertStormResultsImportWorkflow,
        };
    }
}
