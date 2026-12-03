<?php

namespace App\Models;

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\LastWar\Game\AllianceReader;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\DesertStormMatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One squad's Desert Storm match on a given Friday.
 */
#[Fillable(['team_id', 'squad', 'match_on', 'registrants_synced_at', 'participants_synced_at'])]
class DesertStormMatch extends Model
{
    /** @use HasFactory<DesertStormMatchFactory> */
    use HasFactory;

    /**
     * How many starters a squad fields, and so how many assignment slots it has.
     */
    public const int STARTER_SLOTS = 20;

    /**
     * The Friday whose match is still to come at the given moment, by server time.
     *
     * On a Friday that is the day itself, so a sync during match day still targets it.
     */
    public static function upcomingMatchDate(CarbonInterface $moment): CarbonImmutable
    {
        $today = self::serverDate($moment);

        return $today->isFriday() ? $today : $today->next(CarbonInterface::FRIDAY);
    }

    /**
     * The most recent Friday whose server day has ended at the given moment.
     *
     * Results are only read once match day is over, so on a Friday this is the
     * Friday a week earlier.
     */
    public static function latestPlayedMatchDate(CarbonInterface $moment): CarbonImmutable
    {
        return self::serverDate($moment)->previous(CarbonInterface::FRIDAY);
    }

    /**
     * The calendar date on the game server's clock at the given moment.
     */
    public static function serverDate(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)
            ->utc()
            ->addHours(AllianceReader::SERVER_UTC_OFFSET_HOURS)
            ->startOfDay();
    }

    /**
     * Find or start the record of a squad's match on a given Friday.
     *
     * Looked up by date rather than with firstOrCreate, because the date cast stores
     * a full timestamp on SQLite, which a bare `Y-m-d` equality never matches.
     */
    public static function findOrCreateFor(Team $team, DesertStormSquad $squad, CarbonInterface $matchOn): self
    {
        return $team->desertStormMatches()
            ->where('squad', $squad)
            ->whereDate('match_on', $matchOn->toDateString())
            ->first()
            ?? $team->desertStormMatches()->create([
                'squad' => $squad,
                'match_on' => $matchOn->toDateString(),
            ]);
    }

    /**
     * Get the team this match belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get everyone registered for, or recorded playing in, this match.
     *
     * @return HasMany<DesertStormRegistrant, $this>
     */
    public function registrants(): HasMany
    {
        return $this->hasMany(DesertStormRegistrant::class);
    }

    /**
     * Get the starter assignment slots, in position order.
     *
     * @return HasMany<DesertStormSlot, $this>
     */
    public function slots(): HasMany
    {
        return $this->hasMany(DesertStormSlot::class)->orderBy('position');
    }

    /**
     * The same squad's most recent match before this one.
     */
    public function previous(): ?self
    {
        return self::query()
            ->where('team_id', $this->team_id)
            ->where('squad', $this->squad)
            ->whereDate('match_on', '<', $this->match_on->toDateString())
            ->orderByDesc('match_on')
            ->first();
    }

    /**
     * Whether the registrant list has been read for this match.
     */
    public function hasRegistrants(): bool
    {
        return $this->registrants_synced_at !== null;
    }

    /**
     * Whether the results have been read for this match.
     */
    public function hasResults(): bool
    {
        return $this->participants_synced_at !== null;
    }

    /**
     * The registrants the game placed as starters.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    public function starters(): Collection
    {
        return $this->registrants->where('role', DesertStormRole::Starter)->values();
    }

    /**
     * The placed starters grouped by slot name, in slot order.
     *
     * Slots that share a name (two "Hospital Top" slots, say) form one group, and open
     * slots are left out, so the lineup image only shows who is actually going where.
     *
     * @return array<string, list<string>>
     */
    public function lineupGroups(): array
    {
        $this->loadMissing('slots.registrant');

        return $this->slots
            ->filter(fn (DesertStormSlot $slot): bool => $slot->registrant !== null)
            ->groupBy('name')
            ->map(fn ($slots): array => $slots->map(fn (DesertStormSlot $slot): string => $slot->registrant->name)->values()->all())
            ->all();
    }

    /**
     * The names of the registered substitutes, strongest first, for the foot of the lineup image.
     *
     * @return list<string>
     */
    public function lineupSubs(): array
    {
        $this->loadMissing('registrants');

        return $this->registrants
            ->where('role', DesertStormRole::Sub)
            ->sortByDesc('hero_power')
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'squad' => DesertStormSquad::class,
            'match_on' => 'immutable_date',
            'registrants_synced_at' => 'immutable_datetime',
            'participants_synced_at' => 'immutable_datetime',
        ];
    }
}
