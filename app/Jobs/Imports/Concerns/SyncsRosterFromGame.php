<?php

namespace App\Jobs\Imports\Concerns;

use App\Actions\Members\SyncAllianceRoster;
use App\Models\Team;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Refresh a team's roster from the member list read in the same login as an import.
 *
 * A list the sync cannot accept (an empty list, one that breaks the position caps, or
 * names that collide, such as two members swapping names) is recorded as
 * `roster_error` and the import carries on against the roster as it stands.
 */
trait SyncsRosterFromGame
{
    /**
     * @param  list<array{uid: string, name: string, rank: int, power: int}>  $members
     */
    protected function syncRoster(Team $team, array $members): void
    {
        try {
            $this->record(['roster' => app(SyncAllianceRoster::class)->handle($team, $members)]);
        } catch (InvalidArgumentException|ValidationException|UniqueConstraintViolationException $e) {
            $this->record(['roster_error' => $e->getMessage()]);
        }
    }
}
