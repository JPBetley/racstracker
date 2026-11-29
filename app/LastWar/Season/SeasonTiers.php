<?php

namespace App\LastWar\Season;

/**
 * The matchup tiers alliances are grouped into by faction rank.
 */
final class SeasonTiers
{
    /**
     * @return list<array{from: int, to: int, label: string}>
     */
    public static function all(): array
    {
        return array_map(fn (array $tier): array => [
            'from' => $tier[0],
            'to' => $tier[1],
            'label' => "{$tier[0]}–{$tier[1]}",
        ], config('season.tiers'));
    }

    /**
     * The index of the tier a rank falls in; ranks past the last tier join it.
     */
    public static function indexFor(int $rank): int
    {
        foreach (self::all() as $index => $tier) {
            if ($rank <= $tier['to']) {
                return $index;
            }
        }

        return count(self::all()) - 1;
    }

    public static function labelFor(int $rank): string
    {
        return self::all()[self::indexFor($rank)]['label'];
    }
}
