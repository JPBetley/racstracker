<?php

use App\LastWar\Season\SeasonAlliance;
use App\LastWar\Season\SeasonTiers;
use App\Models\SeasonSnapshot;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * How many alliances of our tier each faction lists.
     */
    private const int TIER_ROWS = 5;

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
     * The tier our alliance is matched in, or the first when it is not in the standings.
     */
    #[Computed]
    public function tierIndex(): int
    {
        return $this->ourAlliance === null ? 0 : SeasonTiers::indexFor($this->ourAlliance->matchupRank);
    }

    /**
     * Each faction's total spice, its lead over or gap to the other, and the top of our tier.
     *
     * @return Collection<int, array{faction: int, name: string, ours: bool, total: int, gap: int, alliances: Collection<int, SeasonAlliance>}>
     */
    #[Computed]
    public function factions(): Collection
    {
        $snapshot = $this->snapshot;

        if ($snapshot === null) {
            return collect();
        }

        $standings = $snapshot->standings();

        $factions = collect(array_keys($snapshot->factions))
            ->map(fn ($faction): int => (int) $faction)
            ->map(fn (int $faction): array => [
                'faction' => $faction,
                'name' => $snapshot->factionName($faction),
                'ours' => $faction === $snapshot->our_faction,
                'total' => (int) $standings->where('faction', $faction)->sum(fn (SeasonAlliance $alliance): int => $alliance->spice ?? 0),
                'alliances' => $standings
                    ->filter(fn (SeasonAlliance $alliance): bool => $alliance->faction === $faction
                        && SeasonTiers::indexFor($alliance->matchupRank) === $this->tierIndex)
                    ->take(self::TIER_ROWS)
                    ->values(),
            ]);

        $leader = $factions->max('total');

        return $factions->map(fn (array $faction): array => [
            ...$faction,
            'gap' => $faction['total'] === $leader
                ? $faction['total'] - $factions->where('faction', '!==', $faction['faction'])->max('total')
                : $faction['total'] - $leader,
        ]);
    }
}; ?>

<div class="flex flex-col rounded-xl border border-neutral-200 p-5 dark:border-neutral-700" data-test="dashboard-spice-standings">
    <div class="flex items-start justify-between gap-2">
        <div>
            <flux:heading size="lg">{{ __('Spice Standings') }}</flux:heading>
            <flux:subheading>
                @if ($this->snapshot)
                    {{ $this->snapshot->season->name }}
                    · {{ __('Round :round', ['round' => $this->snapshot->round ?? '—']) }}
                    · {{ __('read :ago', ['ago' => $this->snapshot->taken_at->diffForHumans()]) }}
                    @if ($this->snapshot->ended)
                        · {{ __('season ended') }}
                    @endif
                @else
                    {{ __('No standings read this week') }}
                @endif
            </flux:subheading>
        </div>

        <flux:tooltip :content="__('View every alliance')">
            <flux:button :href="route('season.index')" wire:navigate variant="ghost" size="sm" icon="arrow-up-right" data-test="dashboard-spice-standings-link" />
        </flux:tooltip>
    </div>

    @if ($this->snapshot)
        <div class="mt-4 grid gap-6 lg:grid-cols-2">
            @foreach ($this->factions as $faction)
                <div wire:key="dashboard-faction-{{ $faction['faction'] }}" data-test="dashboard-faction-{{ $faction['faction'] }}">
                    <div class="flex items-center gap-2">
                        <flux:heading>{{ $faction['name'] }}</flux:heading>
                        @if ($faction['ours'])
                            <flux:badge color="green" size="sm" icon="flag">{{ __('Our faction') }}</flux:badge>
                        @endif
                    </div>

                    <div class="mt-1 flex items-baseline gap-2">
                        <span class="text-2xl font-semibold tabular-nums" data-test="dashboard-faction-total">{{ Number::abbreviate($faction['total'], maxPrecision: 2) }}</span>
                        @if ($faction['gap'] > 0)
                            <span class="text-sm text-green-600 dark:text-green-400">{{ __('leads by :gap', ['gap' => Number::abbreviate($faction['gap'], maxPrecision: 2)]) }}</span>
                        @elseif ($faction['gap'] < 0)
                            <span class="text-sm text-red-600 dark:text-red-400">{{ __('behind by :gap', ['gap' => Number::abbreviate(abs($faction['gap']), maxPrecision: 2)]) }}</span>
                        @endif
                    </div>

                    <flux:text size="sm" class="mt-3 text-zinc-500 dark:text-zinc-400">
                        {{ __('Ranks :tier', ['tier' => SeasonTiers::all()[$this->tierIndex]['label']]) }}
                    </flux:text>

                    <div class="mt-1 divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($faction['alliances'] as $alliance)
                            <div
                                @class([
                                    'flex items-center gap-3 px-2 py-1.5 text-sm',
                                    'rounded bg-green-50 dark:bg-green-950/40' => $alliance->allianceId === $this->team->allianceId(),
                                ])
                                wire:key="dashboard-spice-{{ $alliance->allianceId }}"
                                data-test="dashboard-spice-row-{{ $alliance->abbr }}"
                            >
                                <span class="w-6 text-zinc-500 tabular-nums dark:text-zinc-400">{{ $alliance->matchupRank }}</span>
                                <span class="font-medium">{{ $alliance->abbr }}</span>
                                <span class="ms-auto tabular-nums">{{ $alliance->spice === null ? '—' : Number::format($alliance->spice) }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
