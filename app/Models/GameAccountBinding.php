<?php

namespace App\Models;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\GuestDevice;
use Database\Factories\GameAccountBindingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of the web wizard that binds a game account to a team.
 *
 * It carries the bind across requests and queued jobs: the guest the code was
 * requested from (which the redeem step logs back in as), where the bind stands, and what the connection test found. The
 * credentials themselves land on the team's GameAccount.
 */
#[Fillable([
    'team_id', 'user_id', 'email', 'device_id', 'guest_uid', 'guest_token', 'guest_zone', 'status', 'error', 'game_uid', 'zone', 'alliance_id', 'code_sent_at',
])]
#[Hidden(['email', 'device_id', 'guest_token'])]
class GameAccountBinding extends Model
{
    /** @use HasFactory<GameAccountBindingFactory> */
    use HasFactory, MassPrunable;

    /**
     * How long a job may stay in flight before the wizard treats it as dead.
     *
     * The jobs themselves are capped well below this by the queue's timeout.
     */
    public const int STALE_AFTER_SECONDS = 180;

    /**
     * Get the team the account is being bound to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the admin who ran the wizard.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The guest the code was requested from.
     */
    public function guest(): GuestDevice
    {
        return new GuestDevice((string) $this->device_id, (string) $this->guest_uid, $this->guest_token, (string) $this->guest_zone);
    }

    /**
     * Whether a job claimed this bind so long ago that it must have died without reporting back.
     */
    public function isStale(): bool
    {
        return $this->status->inFlight()
            && $this->updated_at->lte(now()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    /**
     * Record a failed step, falling back to the state that lets the admin retry it.
     */
    public function fail(string $error): void
    {
        $this->update([
            'status' => $this->status->retryState(),
            'error' => $error,
        ]);
    }

    /**
     * Finished wizard runs are only kept for a while as a record.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<=', now()->subDays(30));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'guest_token' => 'encrypted',
            'status' => GameBindingStatus::class,
            'code_sent_at' => 'immutable_datetime',
        ];
    }
}
