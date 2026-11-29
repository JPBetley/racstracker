<?php

namespace App\Enums;

/**
 * Whether a Desert Storm registrant was placed as a starter or a substitute.
 */
enum DesertStormRole: string
{
    case Starter = 'starter';
    case Sub = 'sub';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Starter => 'Starter',
            self::Sub => 'Sub',
        };
    }

    /**
     * Resolve a role from the game's assignment state (1 main, 2 substitute), or
     * null for a player registered but not placed.
     */
    public static function fromState(int $state): ?self
    {
        return match ($state) {
            1 => self::Starter,
            2 => self::Sub,
            default => null,
        };
    }
}
