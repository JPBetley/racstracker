<?php

/*
|--------------------------------------------------------------------------
| Season Spice War
|--------------------------------------------------------------------------
|
| Fixed facts about the faction spice (Gold Dust) war, and the defaults the
| Season Setup wizard offers. Each team's season settings (faction names and
| loss rules) are saved per season by the wizard; these only pre-fill it.
| Production is never assumed: it is measured from each alliance's spice
| between refreshes, so it follows Alliance Center and city level-ups.
|
*/

return [

    /*
     * Default faction (`campId`) names, as the client's `SeasonFactionType` enum and
     * English locale define them. The game sends only the id.
     */
    'factions' => [
        1 => 'Scarlet Legion',
        2 => 'Golden Tribe',
    ],

    /*
     * `lw.season.rank.info` rank type for each faction's alliance spice ranking.
     */
    'rankings' => [
        1 => 7,
        2 => 8,
    ],

    /*
     * Default share of spice lost for each destroyed building: the main building
     * (Alliance Center) and each ancillary. Alliance Centers unlock an ancillary at
     * levels 5, 10, 15 and 20, so an alliance has between 0 and the maximum.
     */
    'loss' => [
        'main' => 0.10,
        'ancillary' => 0.05,
        'max_ancillaries' => 4,
    ],

    /*
     * Matchup tiers by faction rank, inclusive.
     */
    'tiers' => [
        [1, 10],
        [11, 20],
        [21, 30],
        [31, 40],
        [41, 100],
    ],

    /*
     * Seconds between reads, so the session looks like a player browsing.
     */
    'pause_seconds' => (float) env('SEASON_READ_PAUSE', 3),

];
