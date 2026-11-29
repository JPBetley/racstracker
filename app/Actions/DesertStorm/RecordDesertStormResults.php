<?php

namespace App\Actions\DesertStorm;

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RecordDesertStormResults
{
    /**
     * Record who took the field in a squad's match, and with what score.
     *
     * Every registrant is marked as having played or missed, starter and sub
     * alike. Anyone on the field who was never recorded as registered (results read
     * for a match whose registrations were not) is added from the results with no
     * placement, since the result mail does not say who started.
     *
     * @param  list<array{uid: string, name: string, score: int, role?: ?DesertStormRole, hero_power?: int, power?: int, army_power?: int}>  $players
     * @return array{played: int, missed: int}
     */
    public function handle(Team $team, CarbonImmutable $matchOn, DesertStormSquad $squad, array $players): array
    {
        $memberIds = $team->roster()->whereNotNull('uid')->pluck('id', 'uid');
        $byUid = collect($players)->keyBy('uid');

        return DB::transaction(function () use ($team, $matchOn, $squad, $memberIds, $byUid): array {
            $match = DesertStormMatch::findOrCreateFor($team, $squad, $matchOn);

            $missed = 0;

            foreach ($match->registrants as $registrant) {
                $player = $byUid->pull($registrant->uid);

                $registrant->update([
                    'played' => $player !== null,
                    'score' => $player['score'] ?? null,
                    'member_id' => $registrant->member_id ?? $memberIds->get($registrant->uid),
                ]);

                $missed += $player === null ? 1 : 0;
            }

            foreach ($byUid as $uid => $player) {
                $match->registrants()->create([
                    'uid' => (string) $uid,
                    'member_id' => $memberIds->get($uid),
                    'name' => $player['name'],
                    'role' => $player['role'] ?? null,
                    'hero_power' => $player['hero_power'] ?? 0,
                    'power' => $player['power'] ?? 0,
                    'army_power' => $player['army_power'] ?? 0,
                    'played' => true,
                    'score' => $player['score'],
                ]);
            }

            $match->update(['participants_synced_at' => now()]);

            $played = $match->registrants()->where('played', true)->count();

            return ['played' => $played, 'missed' => $missed];
        });
    }
}
