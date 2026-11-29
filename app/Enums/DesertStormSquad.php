<?php

namespace App\Enums;

/**
 * One of the alliance's two Desert Storm teams.
 *
 * The game calls them groups 1 and 2; they are "squads" here because "team"
 * already means the alliance tenant throughout the app.
 */
enum DesertStormSquad: string
{
    case A = 'a';
    case B = 'b';

    /**
     * Get the display label for the squad.
     */
    public function label(): string
    {
        return match ($this) {
            self::A => 'Team A',
            self::B => 'Team B',
        };
    }

    /**
     * The game's group number for this squad.
     */
    public function group(): int
    {
        return match ($this) {
            self::A => 1,
            self::B => 2,
        };
    }

    /**
     * Resolve a squad from the game's group number, or null for anything else.
     */
    public static function fromGroup(int $group): ?self
    {
        return match ($group) {
            1 => self::A,
            2 => self::B,
            default => null,
        };
    }
}
