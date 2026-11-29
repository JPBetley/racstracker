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
     * The poster art this squad's lineup image is drawn over.
     */
    public function posterPath(): string
    {
        return resource_path("images/desert-storm/team-{$this->value}.png");
    }

    /**
     * How far down this squad's poster the art band starts, as a fraction of its height,
     * so the band frames the faces rather than the sky.
     */
    public function posterArtOffset(): float
    {
        return match ($this) {
            self::A => 0.08,
            self::B => 0.0,
        };
    }

    /**
     * The accent colour drawn over this squad's lineup image, as RGB.
     *
     * @return array{int, int, int}
     */
    public function imageAccent(): array
    {
        return match ($this) {
            self::A => [230, 57, 70],
            self::B => [255, 193, 7],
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
