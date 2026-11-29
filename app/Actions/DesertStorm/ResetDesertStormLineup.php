<?php

namespace App\Actions\DesertStorm;

use App\Models\DesertStormMatch;
use Illuminate\Support\Facades\DB;

class ResetDesertStormLineup
{
    public function __construct(private SuggestDesertStormLineup $suggest) {}

    /**
     * Replace a match's lineup with the suggested one.
     *
     * Slot names typed this week are kept; only the players are reassigned.
     */
    public function handle(DesertStormMatch $match): void
    {
        $suggestion = $this->suggest->handle($match);
        $names = $match->slots()->pluck('name', 'position');

        DB::transaction(function () use ($match, $suggestion, $names): void {
            foreach ($suggestion['slots'] as $position => $slot) {
                $match->slots()->updateOrCreate(['position' => $position], [
                    'name' => $names->get($position) ?? $slot['name'],
                    'desert_storm_registrant_id' => $slot['registrant_id'],
                ]);
            }
        });
    }
}
