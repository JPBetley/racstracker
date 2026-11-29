<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WaitingForInviteController extends Controller
{
    /**
     * Show the holding page for users who have not been added to a team yet.
     */
    public function __invoke(Request $request): View|RedirectResponse
    {
        $team = $request->user()->currentTeam ?? $request->user()->fallbackTeam();

        if ($team) {
            return redirect()->route('dashboard', ['current_team' => $team->slug]);
        }

        return view('pages::auth.waiting-for-invite');
    }
}
