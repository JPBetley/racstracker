<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferTeamOwnership
{
    /**
     * Hand the team to another member, stepping the current owner down to admin.
     *
     * Both roles change in one locked transaction so the team never has zero or two owners.
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $currentOwner, User $newOwner): void
    {
        DB::transaction(function () use ($team, $currentOwner, $newOwner) {
            $memberships = $team->memberships()
                ->whereIn('user_id', [$currentOwner->id, $newOwner->id])
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            if ($memberships->get($currentOwner->id)?->role !== TeamRole::Owner) {
                throw ValidationException::withMessages([
                    'newOwner' => __('Only the team owner can transfer ownership.'),
                ]);
            }

            if ($newOwner->is($currentOwner) || ! $memberships->has($newOwner->id)) {
                throw ValidationException::withMessages([
                    'newOwner' => __('Ownership can only go to another member of this team.'),
                ]);
            }

            $memberships->get($newOwner->id)->update(['role' => TeamRole::Owner]);
            $memberships->get($currentOwner->id)->update(['role' => TeamRole::Admin]);
        });
    }
}
