<?php

namespace App\Actions\Season;

use App\Actions\Imports\StartImport;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\Import;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RefreshSeasonSnapshot
{
    /**
     * A refresh still marked running after this long has died without being failed.
     */
    public const int STALE_AFTER_MINUTES = 10;

    public function __construct(private StartImport $startImport) {}

    /**
     * Queue a season refresh from the game, unless one is already running.
     *
     * @throws ValidationException when no season is set up, no game account is bound, or a refresh is running.
     */
    public function handle(Team $team, User $user): Import
    {
        Gate::forUser($user)->authorize('manageSeason', $team);

        if ($team->currentSeason() === null) {
            throw ValidationException::withMessages(['refresh' => __('Set up the season before refreshing.')]);
        }

        if ($team->gameAccount === null) {
            throw ValidationException::withMessages(['refresh' => __('Bind a game account to this team before refreshing.')]);
        }

        return Cache::lock("season-refresh:{$team->id}", 10)->block(5, function () use ($team, $user): Import {
            if (self::running($team) !== null) {
                throw ValidationException::withMessages(['refresh' => __('A refresh is already running.')]);
            }

            return $this->startImport->handle($team, $user, ImportType::SeasonSnapshot, []);
        });
    }

    /**
     * The team's season refresh that is still queued or running, if any.
     */
    public static function running(Team $team): ?Import
    {
        return $team->imports()
            ->where('type', ImportType::SeasonSnapshot)
            ->whereIn('status', [ImportStatus::Pending, ImportStatus::Processing])
            ->where('created_at', '>=', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->latest('id')
            ->first();
    }
}
