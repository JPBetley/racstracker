<?php

use App\Console\Commands\PruneImportScreenshots;
use App\Console\Commands\SyncDesertStormRegistrants;
use App\Console\Commands\SyncDesertStormResults;
use App\Console\Commands\SyncGameVsScores;
use App\Models\GameAccountBinding;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Sweep uploaded screenshots once OCR is long done with them.
 *
 * Nothing in the import flow deletes them, so without this the storage disk grows by
 * every screenshot ever uploaded.
 */
Schedule::command(PruneImportScreenshots::class)
    ->dailyAt('03:30')
    ->onOneServer();

/**
 * Pull each roster and this week's VS standings from the game every night, a half-hour before reset.
 *
 * Reset is always 02:00 UTC regardless of daylight saving, so each run
 * captures a nearly complete day, and Monday's run records the previous week's
 * final totals. Logging in kicks the bound account off any other device.
 *
 * One login reads both the alliance member list and the ranking, and the roster is
 * synced first so new members are matched to their scores in the same run. This
 * replaces the separate roster sweep, which remains as `import:alliance-rosters`
 * for running by hand.
 */
Schedule::command(SyncGameVsScores::class)
    ->dailyAt('01:30')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

/**
 * Drop old game account setup runs; they only matter while the wizard is open.
 */
Schedule::command('model:prune', ['--model' => [GameAccountBinding::class]])
    ->dailyAt('03:45')
    ->onOneServer();

/**
 * Read who played in Friday's Desert Storm, early Saturday by server time (04:00,
 * UTC-2 year round), with Sunday as a retry for any squad the game had not yet
 * reported. The retry skips teams whose squads both have results, so it only logs
 * in when it has something to fetch.
 */
Schedule::command(SyncDesertStormResults::class)
    ->weekends()
    ->at('06:00')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

/**
 * Read the upcoming Friday's Desert Storm registrants on Thursday at 06:00 server
 * time, once starters and subs are locked in, so the lineup can be planned.
 */
Schedule::command(SyncDesertStormRegistrants::class)
    ->thursdays()
    ->at('08:00')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();
