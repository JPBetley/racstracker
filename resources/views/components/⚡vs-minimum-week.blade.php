<?php

use App\Models\Score;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * How many Members below the VS Minimum the card names.
     */
    public const int SHOWN_BELOW = 4;

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    /**
     * The most recent VS Week this team has any scores for, as the column stores it.
     */
    #[Computed]
    public function latestWeek(): ?string
    {
        return Score::query()
            ->whereRelation('member', 'team_id', $this->team->id)
            ->max('week_start');
    }

    #[Computed]
    public function weekStart(): ?CarbonImmutable
    {
        return $this->latestWeek === null ? null : CarbonImmutable::parse($this->latestWeek);
    }

    /**
     * Whether that week is still being played, Monday through Saturday.
     */
    #[Computed]
    public function inProgress(): bool
    {
        return $this->weekStart !== null
            && CarbonImmutable::today()->between($this->weekStart, $this->weekStart->addDays(5));
    }

    /**
     * @return Collection<int, Score>
     */
    #[Computed]
    public function scores(): Collection
    {
        if ($this->weekStart === null) {
            return new Collection;
        }

        return Score::query()
            ->with('member')
            ->whereRelation('member', 'team_id', $this->team->id)
            ->where('week_start', $this->latestWeek)
            ->get();
    }

    #[Computed]
    public function metCount(): int
    {
        return $this->scores->filter(fn (Score $score): bool => $score->points >= $this->team->vs_minimum)->count();
    }

    /**
     * Members short of the VS Minimum, furthest short first.
     *
     * @return Collection<int, Score>
     */
    #[Computed]
    public function below(): Collection
    {
        return $this->scores
            ->filter(fn (Score $score): bool => $score->points < $this->team->vs_minimum)
            ->sortBy('points')
            ->values();
    }
}; ?>

<div class="relative flex aspect-video flex-col overflow-hidden rounded-xl border border-neutral-200 p-5 dark:border-neutral-700" data-test="dashboard-vs-minimum">
    <div class="flex items-start justify-between gap-2">
        <div>
            <flux:heading size="lg">{{ __('VS Minimum') }}</flux:heading>
            <flux:subheading>
                @if ($this->weekStart)
                    {{ $this->weekStart->format('M j') }} – {{ $this->weekStart->addDays(5)->format('M j') }}
                    · {{ $this->inProgress ? __('in progress') : __('final') }}
                @else
                    {{ __('No scores recorded yet') }}
                @endif
            </flux:subheading>
        </div>

        <flux:tooltip :content="__('View the full leaderboard')">
            <flux:button :href="route('scores.index')" wire:navigate variant="ghost" size="sm" icon="arrow-up-right" data-test="dashboard-vs-minimum-link" />
        </flux:tooltip>
    </div>

    <div class="mt-4 flex flex-1 flex-col justify-center gap-3">
        @if ($this->team->vs_minimum === 0)
            <flux:text class="text-zinc-400 dark:text-zinc-500" data-test="dashboard-vs-minimum-unset">
                {{ __('No VS Minimum is set. Set one in team settings to track it here.') }}
            </flux:text>
        @elseif ($this->scores->isEmpty())
            <flux:text class="text-zinc-400 dark:text-zinc-500" data-test="dashboard-vs-minimum-empty">
                {{ __('Enter a week of VS scores to see who met the minimum.') }}
            </flux:text>
        @else
            <div class="flex items-baseline gap-2">
                <span class="text-2xl font-semibold tabular-nums" data-test="dashboard-vs-minimum-met">{{ $this->metCount }} / {{ $this->scores->count() }}</span>
                <flux:text>{{ __('reached :minimum', ['minimum' => Number::abbreviate($this->team->vs_minimum, maxPrecision: 2)]) }}</flux:text>
            </div>

            @if ($this->below->isNotEmpty())
                <div class="space-y-1">
                    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                        {{ $this->inProgress ? __('Below so far') : __('Missed') }}
                    </flux:text>

                    @foreach ($this->below->take($this::SHOWN_BELOW) as $score)
                        <div class="flex items-center gap-2 text-sm" wire:key="vs-below-{{ $score->id }}" data-test="dashboard-vs-minimum-below">
                            <span class="truncate font-medium">{{ $score->member->name }}</span>
                            <span class="ms-auto shrink-0 text-zinc-500 tabular-nums dark:text-zinc-400">{{ number_format($score->points) }}</span>
                        </div>
                    @endforeach

                    @if ($this->below->count() > $this::SHOWN_BELOW)
                        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400" data-test="dashboard-vs-minimum-more">
                            {{ __('and :count more', ['count' => $this->below->count() - $this::SHOWN_BELOW]) }}
                        </flux:text>
                    @endif
                </div>
            @else
                <flux:text class="text-green-600 dark:text-green-400" data-test="dashboard-vs-minimum-all-met">
                    {{ __('Everyone reached the minimum.') }}
                </flux:text>
            @endif
        @endif
    </div>
</div>
