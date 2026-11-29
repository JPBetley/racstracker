<?php

namespace App\Actions\DesertStorm;

use App\Enums\DesertStormRole;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use Illuminate\Support\Collection;

class SuggestDesertStormLineup
{
    /**
     * Suggest which starter takes each assignment slot, building on last week's lineup.
     *
     * Starters who held a slot last week and start again keep it. The slots left by
     * last week's starters who no longer start are ranked by that player's hero
     * power (this week's if they registered again, otherwise last week's), and
     * this week's new starters are ranked the same way; the strongest newcomer then
     * takes the strongest leaver's slot, and so on down both lists. A slot that was
     * empty last week ranks below every leaver. Slots left over stay empty, and
     * newcomers left over are reported as unplaced.
     *
     * With no earlier lineup to build on, starters fill the slots strongest first.
     * Slot names carry over from last week, or default to "Slot N".
     *
     * @return array{slots: array<int, array{name: string, registrant_id: ?int}>, unplaced: list<int>}
     */
    public function handle(DesertStormMatch $match): array
    {
        $starters = $match->registrants()
            ->where('role', DesertStormRole::Starter)
            ->get()
            ->sortByDesc('hero_power')
            ->values();

        $previous = $match->previous();
        $previousSlots = $previous?->slots()->with('registrant')->get()->keyBy('position') ?? collect();

        $slots = [];

        foreach (range(1, DesertStormMatch::STARTER_SLOTS) as $position) {
            $slots[$position] = [
                'name' => $previousSlots->get($position)?->name ?? "Slot {$position}",
                'registrant_id' => null,
            ];
        }

        if ($previousSlots->whereNotNull('desert_storm_registrant_id')->isEmpty()) {
            return $this->fillByPower($slots, $starters);
        }

        $startersByUid = $starters->keyBy('uid');
        $continuing = [];

        foreach ($previousSlots as $position => $slot) {
            $uid = $slot->registrant?->uid;

            if ($uid !== null && $startersByUid->has($uid)) {
                $slots[$position]['registrant_id'] = $startersByUid->get($uid)->id;
                $continuing[] = $uid;
            }
        }

        $thisWeekPower = $this->heroPowerThisWeek($match);

        $outgoing = collect(range(1, DesertStormMatch::STARTER_SLOTS))
            ->reject(fn (int $position): bool => $slots[$position]['registrant_id'] !== null)
            ->map(function (int $position) use ($previousSlots, $thisWeekPower): array {
                $leaver = $previousSlots->get($position)?->registrant;

                return [
                    'position' => $position,
                    'power' => $leaver === null ? -1 : ($thisWeekPower->get($leaver->uid) ?? $leaver->hero_power),
                ];
            })
            ->sortBy([['power', 'desc'], ['position', 'asc']])
            ->values();

        $incoming = $starters->reject(fn (DesertStormRegistrant $starter): bool => in_array($starter->uid, $continuing, true))->values();

        foreach ($outgoing as $index => $slot) {
            $newcomer = $incoming->get($index);

            if ($newcomer !== null) {
                $slots[$slot['position']]['registrant_id'] = $newcomer->id;
            }
        }

        return [
            'slots' => $slots,
            'unplaced' => $incoming->slice($outgoing->count())->pluck('id')->values()->all(),
        ];
    }

    /**
     * @param  array<int, array{name: string, registrant_id: ?int}>  $slots
     * @param  Collection<int, DesertStormRegistrant>  $starters
     * @return array{slots: array<int, array{name: string, registrant_id: ?int}>, unplaced: list<int>}
     */
    private function fillByPower(array $slots, Collection $starters): array
    {
        foreach (array_keys($slots) as $index => $position) {
            $slots[$position]['registrant_id'] = $starters->get($index)?->id;
        }

        return [
            'slots' => $slots,
            'unplaced' => $starters->slice(count($slots))->pluck('id')->values()->all(),
        ];
    }

    /**
     * Each player's hero power as registered this week, in either squad.
     *
     * @return Collection<string, int>
     */
    private function heroPowerThisWeek(DesertStormMatch $match): Collection
    {
        return DesertStormRegistrant::query()
            ->whereHas('match', fn ($query) => $query
                ->where('team_id', $match->team_id)
                ->whereDate('match_on', $match->match_on->toDateString()))
            ->pluck('hero_power', 'uid');
    }
}
