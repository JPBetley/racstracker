<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasTeam
{
    /**
     * Send users who belong to no team to the waiting-for-invite page, and
     * repair a current team the user no longer belongs to.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $currentTeam = $user->currentTeam;

        if (! $currentTeam || ! $user->belongsToTeam($currentTeam)) {
            $user->switchToFallbackTeam();
        }

        if (! $user->currentTeam) {
            return redirect()->route('waiting-for-invite');
        }

        return $next($request);
    }
}
