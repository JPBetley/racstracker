<?php

namespace App\Actions\DesertStorm;

use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RecordDesertStormRegistrants
{
    public function __construct(private ResetDesertStormLineup $resetLineup) {}

    /**
     * Record who is registered for each squad's match on the given Friday.
     *
     * The game's list replaces whatever was stored: players who have dropped out
     * since the last read are removed, and anyone still listed has their placement
     * and powers refreshed. Players are linked to roster members by game uid.
     *
     * A squad with no lineup yet gets the suggested one, so the planner opens on
     * it. A squad that already has one keeps it, so a late re-sync never throws
     * away edits; slots whose player dropped out are left empty.
     *
     * An empty list for both squads is refused: it means registration has not
     * opened or the account cannot see it, and storing it would wipe the week.
     *
     * @param  list<array{uid: string, name: string, squad: DesertStormSquad, role: DesertStormRole, hero_power: int, power: int, army_power: int}>  $registrants
     * @return array<string, array{starters: int, subs: int}>
     *
     * @throws InvalidArgumentException
     */
    public function handle(Team $team, CarbonImmutable $matchOn, array $registrants): array
    {
        if ($registrants === []) {
            throw new InvalidArgumentException('The game listed nobody registered for Desert Storm; refusing to clear the lineup.');
        }

        $memberIds = $team->roster()->whereNotNull('uid')->pluck('id', 'uid');

        return DB::transaction(function () use ($team, $matchOn, $registrants, $memberIds): array {
            $counts = [];
            $matches = [];

            foreach (DesertStormSquad::cases() as $squad) {
                $listed = collect($registrants)->where('squad', $squad)->keyBy('uid');

                $match = DesertStormMatch::findOrCreateFor($team, $squad, $matchOn);

                $match->registrants()->whereNotIn('uid', $listed->keys()->all())->delete();

                foreach ($listed as $uid => $row) {
                    $match->registrants()->updateOrCreate(['uid' => (string) $uid], [
                        'member_id' => $memberIds->get($uid),
                        'name' => $row['name'],
                        'role' => $row['role'],
                        'hero_power' => $row['hero_power'],
                        'power' => $row['power'],
                        'army_power' => $row['army_power'],
                    ]);
                }

                $match->update(['registrants_synced_at' => now()]);
                $matches[] = $match;

                $counts[$squad->value] = [
                    'starters' => $listed->where('role', DesertStormRole::Starter)->count(),
                    'subs' => $listed->where('role', DesertStormRole::Sub)->count(),
                ];
            }

            // Seeded only once both squads are stored, so a starter who moved squads is
            // ranked by this week's power in the lineup they left.
            foreach ($matches as $match) {
                if (! $match->slots()->exists()) {
                    $this->resetLineup->handle($match);
                }
            }

            return $counts;
        });
    }
}
