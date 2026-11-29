<?php

use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use App\Models\Team;
use Carbon\CarbonImmutable;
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

    /**
     * The Friday whose match is still to come, by server time.
     */
    #[Computed]
    public function matchDate(): CarbonImmutable
    {
        return DesertStormMatch::upcomingMatchDate(now());
    }

    /**
     * Each squad's registrations and lineup for that Friday.
     *
     * @return list<array{squad: DesertStormSquad, synced: bool, registered: int, placed: int, slots: int}>
     */
    #[Computed]
    public function squads(): array
    {
        $matches = $this->team->desertStormMatches()
            ->whereDate('match_on', $this->matchDate->toDateString())
            ->withCount([
                'registrants',
                'slots as placed_count' => fn ($query) => $query->whereNotNull('desert_storm_registrant_id'),
            ])
            ->get()
            ->keyBy(fn (DesertStormMatch $match): string => $match->squad->value);

        return array_map(function (DesertStormSquad $squad) use ($matches): array {
            $match = $matches->get($squad->value);

            return [
                'squad' => $squad,
                'synced' => $match?->hasRegistrants() ?? false,
                'registered' => $match->registrants_count ?? 0,
                'placed' => $match->placed_count ?? 0,
                'slots' => min(DesertStormMatch::STARTER_SLOTS, $match->registrants_count ?? 0),
            ];
        }, DesertStormSquad::cases());
    }

    public function when(): string
    {
        $today = DesertStormMatch::serverDate(now());

        return match (true) {
            $this->matchDate->isSameDay($today) => __('today'),
            $this->matchDate->isSameDay($today->addDay()) => __('tomorrow'),
            default => __('in :days days', ['days' => (int) $today->diffInDays($this->matchDate)]),
        };
    }
}; ?>

<div class="relative flex aspect-video flex-col overflow-hidden rounded-xl border border-neutral-200 p-5 dark:border-neutral-700" data-test="dashboard-desert-storm">
    <div class="flex items-start justify-between gap-2">
        <div>
            <flux:heading size="lg">{{ __('Next Desert Storm') }}</flux:heading>
            <flux:subheading>{{ $this->matchDate->format('D M j') }} · {{ $this->when() }}</flux:subheading>
        </div>

        <flux:tooltip :content="__('Plan the lineups')">
            <flux:button :href="route('desert-storm.index')" wire:navigate variant="ghost" size="sm" icon="arrow-up-right" data-test="dashboard-desert-storm-link" />
        </flux:tooltip>
    </div>

    <div class="mt-4 flex flex-1 flex-col justify-center gap-4">
        @foreach ($this->squads as $row)
            <a
                href="{{ route('desert-storm.index', ['squad' => $row['squad']->value, 'match' => $this->matchDate->toDateString()]) }}"
                wire:navigate
                class="-mx-2 flex items-center gap-3 rounded-lg px-2 py-1 hover:bg-zinc-50 dark:hover:bg-zinc-800/50"
                wire:key="dashboard-ds-{{ $row['squad']->value }}"
                data-test="dashboard-desert-storm-{{ $row['squad']->value }}"
            >
                <div class="min-w-0">
                    <div class="font-medium">{{ $row['squad']->label() }}</div>
                    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                        @if ($row['synced'])
                            {{ __(':count registered', ['count' => $row['registered']]) }}
                            · {{ __(':placed / :total starters placed', ['placed' => $row['placed'], 'total' => DesertStormMatch::STARTER_SLOTS]) }}
                        @else
                            {{ __('Registrations not synced yet') }}
                        @endif
                    </flux:text>
                </div>

                <div class="ms-auto shrink-0">
                    @if (! $row['synced'])
                        <flux:badge size="sm" color="zinc">{{ __('Waiting') }}</flux:badge>
                    @elseif ($row['registered'] === 0)
                        <flux:badge size="sm" color="red">{{ __('Nobody signed up') }}</flux:badge>
                    @elseif ($row['placed'] >= $row['slots'])
                        <flux:badge size="sm" color="green" icon="check" data-test="dashboard-desert-storm-ready">{{ __('Lineup set') }}</flux:badge>
                    @else
                        <flux:badge size="sm" color="amber" data-test="dashboard-desert-storm-open">{{ __('Open slots') }}</flux:badge>
                    @endif
                </div>
            </a>
        @endforeach
    </div>
</div>
