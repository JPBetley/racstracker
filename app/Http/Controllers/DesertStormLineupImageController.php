<?php

namespace App\Http\Controllers;

use App\Actions\DesertStorm\DrawLineupOnPoster;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Draws a match's lineup poster on request, inline for the preview or as a download.
 *
 * Nothing is stored: drawing takes a fraction of a second, so the image always
 * matches the lineup as it stands.
 */
class DesertStormLineupImageController extends Controller
{
    public function __invoke(Request $request, Team $currentTeam, DesertStormMatch $desertStormMatch, DrawLineupOnPoster $draw): Response
    {
        abort_if($desertStormMatch->lineupGroups() === [], 404);

        $name = "desert-storm-team-{$desertStormMatch->squad->value}-{$desertStormMatch->match_on->toDateString()}.png";
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($draw->handle($desertStormMatch), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => "{$disposition}; filename=\"{$name}\"",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
