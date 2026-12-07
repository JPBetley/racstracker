<?php

namespace App\Models;

use Database\Factories\ConductorAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['team_id', 'member_id', 'assigned_on', 'is_mvp'])]
class ConductorAssignment extends Model
{
    /** @use HasFactory<ConductorAssignmentFactory> */
    use HasFactory;

    /**
     * How many members may conduct the train on one day.
     */
    public const PER_DAY = 2;

    /**
     * Get the team this assignment belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the member serving as train conductor on this day.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assigned_on' => 'immutable_date',
            'is_mvp' => 'boolean',
        ];
    }
}
