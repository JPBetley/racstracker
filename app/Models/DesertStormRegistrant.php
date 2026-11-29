<?php

namespace App\Models;

use App\Enums\DesertStormRole;
use Database\Factories\DesertStormRegistrantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A player registered for a Desert Storm match, with how they did once results are in.
 *
 * `played` stays null until the match's results are read; after that it is true
 * for anyone the game lists on the battlefield and false for everyone else.
 */
#[Fillable(['desert_storm_match_id', 'member_id', 'uid', 'name', 'role', 'hero_power', 'power', 'army_power', 'played', 'score'])]
class DesertStormRegistrant extends Model
{
    /** @use HasFactory<DesertStormRegistrantFactory> */
    use HasFactory;

    /**
     * Get the match this registration is for.
     *
     * @return BelongsTo<DesertStormMatch, $this>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(DesertStormMatch::class, 'desert_storm_match_id');
    }

    /**
     * Get the roster member this player was matched to, if any.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * Whether results are in and this player never took the field.
     */
    public function missed(): bool
    {
        return $this->played === false;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => DesertStormRole::class,
            'hero_power' => 'integer',
            'power' => 'integer',
            'army_power' => 'integer',
            'played' => 'boolean',
            'score' => 'integer',
        ];
    }
}
