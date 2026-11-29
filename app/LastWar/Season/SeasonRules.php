<?php

namespace App\LastWar\Season;

/**
 * How much spice each destroyed building costs in a season.
 */
final readonly class SeasonRules
{
    public function __construct(
        public float $main,
        public float $ancillary,
        public int $maxAncillaries,
    ) {}

    /**
     * The rules the Season Setup wizard offers by default.
     */
    public static function defaults(): self
    {
        return new self(
            (float) config('season.loss.main'),
            (float) config('season.loss.ancillary'),
            (int) config('season.loss.max_ancillaries'),
        );
    }

    /**
     * Share of spice lost when these buildings are destroyed.
     */
    public function share(bool $main, int $ancillaries): float
    {
        return ($main ? $this->main : 0) + $ancillaries * $this->ancillary;
    }

    /**
     * Ancillary buildings, from the share of spice the faction screen says can be
     * taken from it: the main building's share plus one per ancillary.
     */
    public function ancillariesFromShare(float $share): int
    {
        if ($this->ancillary <= 0) {
            return 0;
        }

        return max(0, min($this->maxAncillaries, (int) round(($share - $this->main) / $this->ancillary)));
    }
}
