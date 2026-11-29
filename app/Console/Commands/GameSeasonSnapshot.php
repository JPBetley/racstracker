<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithGameAccount;
use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\SeasonReader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('lastwar:game-season {team : The team slug}
    {--output= : Where to write the JSON snapshot (defaults to storage/app/season/)}
    {--pause= : Seconds to wait between reads (defaults to the season config)}')]
#[Description('Read a raw season snapshot (factions, spice, rankings, battle history) in one login (kicks the account off other devices)')]
class GameSeasonSnapshot extends Command
{
    use InteractsWithGameAccount;

    /**
     * Execute the console command.
     */
    public function handle(SeasonReader $reader): int
    {
        $account = $this->resolveGameAccount();

        if ($account === null) {
            return self::FAILURE;
        }

        $pause = $this->option('pause') ?? config('season.pause_seconds');

        try {
            $snapshot = $reader->snapshot(
                $account,
                max(0.0, (float) $pause),
                fn (string $command, array $params) => $this->line("Reading <comment>{$command}</comment> ".json_encode((object) $params)),
            );
        } catch (GameClientException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $path = $this->option('output') ?: storage_path('app/season/snapshot-'.now()->format('Ymd-His').'.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, (string) json_encode(
            ['taken_at' => now()->toIso8601String(), ...$snapshot],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        ));

        $this->table(['Command', 'Params', 'Result'], array_map(fn (array $read): array => [
            $read['command'],
            json_encode((object) $read['params']),
            $read['error'] ?? 'ok ('.count($read['reply'] ?? []).' fields)',
        ], $snapshot['reads']));

        $failed = count(array_filter($snapshot['reads'], fn (array $read): bool => $read['error'] !== null));

        $this->info(sprintf(
            'Saved %d reads (%d failed) for season %s round %s across warzones [%s] to %s',
            count($snapshot['reads']),
            $failed,
            $snapshot['game_season_id'] ?? 'unknown',
            $snapshot['round'] ?? 'unknown',
            implode(', ', $snapshot['server_ids']),
            $path,
        ));

        return self::SUCCESS;
    }
}
