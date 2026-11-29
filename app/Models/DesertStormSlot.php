<?php

namespace App\Models;

use Database\Factories\DesertStormSlotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One named starter assignment (a job or building) in a match's lineup.
 */
#[Fillable(['desert_storm_match_id', 'position', 'name', 'desert_storm_registrant_id'])]
class DesertStormSlot extends Model
{
    /** @use HasFactory<DesertStormSlotFactory> */
    use HasFactory;

    /**
     * Get the match this slot belongs to.
     *
     * @return BelongsTo<DesertStormMatch, $this>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(DesertStormMatch::class, 'desert_storm_match_id');
    }

    /**
     * Get the starter assigned to this slot.
     *
     * @return BelongsTo<DesertStormRegistrant, $this>
     */
    public function registrant(): BelongsTo
    {
        return $this->belongsTo(DesertStormRegistrant::class, 'desert_storm_registrant_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }
}
