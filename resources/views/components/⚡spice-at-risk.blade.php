<?php

use App\LastWar\Season\SeasonAlliance;
use App\LastWar\Season\SeasonTiers;
use App\Models\SeasonSnapshot;
use App\Models\Team;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function snapshot(): ?SeasonSnapshot
    {
        return $this->team->liveSeasonSnapshot();
    }

    #[Computed]
    public function ourAlliance(): ?SeasonAlliance
    {
        return $this->snapshot?->standings()->first(fn (SeasonAlliance $alliance): bool => $alliance->allianceId === $this->team->allianceId());
    }

    /**
     * The enemy alliance in our tier with the most spice to take.
     */
    #[Computed]
    public function richestTarget(): ?SeasonAlliance
    {
        $ours = $this->ourAlliance;

        if ($ours === null) {
            return null;
        }

        $tier = SeasonTiers::indexFor($ours->matchupRank);

        return $this->snapshot->standings()
            ->filter(fn (SeasonAlliance $alliance): bool => $alliance->faction !== $ours->faction
                && SeasonTiers::indexFor($alliance->matchupRank) === $tier)
            ->sortByDesc(fn (SeasonAlliance $alliance): int => $alliance->spice ?? 0)
            ->first();
    }
}; ?>

<div class="relative flex aspect-video flex-col overflow-hidden rounded-xl border border-neutral-200 p-5 dark:border-neutral-700" data-test="dashboard-spice-at-risk">
    <div class="flex items-start justify-between gap-2">
        <div>
            <flux:heading size="lg">{{ __('Spice at Risk') }}</flux:heading>
            <flux:subheading>
                @if ($this->ourAlliance)
                    {{ __(':abbr holds :spice', ['abbr' => $this->ourAlliance->abbr, 'spice' => Number::format($this->ourAlliance->spice ?? 0)]) }}
                    @if ($this->ourAlliance->overallRank)
                        · <span data-test="dashboard-spice-overall">{{ __('#:rank overall', ['rank' => $this->ourAlliance->overallRank]) }}</span>
                    @endif
                @else
                    {{ __('What a battle could cost us') }}
                @endif
            </flux:subheading>
        </div>

        <flux:tooltip :content="__('View the full breakdown')">
            <flux:button :href="route('season.index')" wire:navigate variant="ghost" size="sm" icon="arrow-up-right" data-test="dashboard-spice-at-risk-link" />
        </flux:tooltip>
    </div>

    <div class="mt-4 flex flex-1 flex-col justify-center gap-3">
        @if ($alliance = $this->ourAlliance)
            <div>
                <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">{{ __('Full wipe') }}</flux:text>
                <div class="text-2xl font-semibold text-red-600 tabular-nums dark:text-red-400" data-test="dashboard-spice-full-wipe">
                    {{ $alliance->ancillaries === null ? '~' : '' }}{{ Number::format($alliance->fullWipeLoss()) }}
                </div>
            </div>

            <div class="flex gap-6 text-sm">
                <div>
                    <div class="text-zinc-500 dark:text-zinc-400">{{ __('Main building') }}</div>
                    <div class="tabular-nums" data-test="dashboard-spice-main">{{ Number::format($alliance->loss(true, 0)) }}</div>
                </div>
                <div>
                    <div class="text-zinc-500 dark:text-zinc-400">{{ __('Each ancillary') }}</div>
                    <div class="tabular-nums" data-test="dashboard-spice-ancillary">{{ Number::format($alliance->loss(false, 1)) }}</div>
                </div>
            </div>

            @if ($target = $this->richestTarget)
                <flux:text size="sm" data-test="dashboard-spice-target">
                    {{ __('Richest target in our tier: :abbr, :loss on a full wipe', ['abbr' => $target->abbr, 'loss' => Number::format($target->fullWipeLoss())]) }}
                </flux:text>
            @endif
        @else
            <flux:text class="text-zinc-400 dark:text-zinc-500" data-test="dashboard-spice-at-risk-empty">
                {{ __('Our alliance is not in the latest standings.') }}
            </flux:text>
        @endif
    </div>
</div>
