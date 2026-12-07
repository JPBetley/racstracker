<?php

use App\Models\ConductorAssignment;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?string $timezone = null;

    /**
     * Set the active timezone from the browser so "today" matches the viewer.
     */
    public function setTimezone(string $timezone): void
    {
        if ($timezone === $this->timezone || ! in_array($timezone, timezone_identifiers_list(), true)) {
            return;
        }

        $this->timezone = $timezone;

        unset($this->today, $this->assignments);
    }

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    /**
     * The current date in the viewer's timezone, falling back to the app default.
     */
    #[Computed]
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::today($this->timezone ?? config('app.timezone'));
    }

    /**
     * The two days this card covers.
     *
     * @return array<int, array{key: string, label: string, day: CarbonImmutable}>
     */
    #[Computed]
    public function days(): array
    {
        return [
            ['key' => 'today', 'label' => __('Today'), 'day' => $this->today],
            ['key' => 'tomorrow', 'label' => __('Tomorrow'), 'day' => $this->today->addDay()],
        ];
    }

    /**
     * Whoever is conducting on each of those days, grouped by date, MVP first.
     *
     * The window is fetched a day wide and narrowed in PHP: the date cast writes
     * a full timestamp, so a bare `Y-m-d` upper bound drops the last day on
     * SQLite.
     *
     * @return Collection<string, EloquentCollection<int, ConductorAssignment>>
     */
    #[Computed]
    public function assignments(): Collection
    {
        $wanted = array_map(fn (array $slot): string => $slot['day']->toDateString(), $this->days);

        return $this->team->conductorAssignments()
            ->with('member')
            ->whereBetween('assigned_on', [$this->today->toDateString(), $this->today->addDays(2)->toDateString()])
            ->orderByDesc('is_mvp')
            ->orderBy('id')
            ->get()
            ->filter(fn (ConductorAssignment $assignment): bool => in_array($assignment->assigned_on->toDateString(), $wanted, true))
            ->groupBy(fn (ConductorAssignment $assignment): string => $assignment->assigned_on->toDateString());
    }

    /**
     * @return EloquentCollection<int, ConductorAssignment>
     */
    public function assignmentsFor(CarbonImmutable $day): EloquentCollection
    {
        return $this->assignments->get($day->toDateString(), new EloquentCollection);
    }
}; ?>

<div
    class="relative flex aspect-video flex-col overflow-hidden rounded-xl border border-neutral-200 p-5 dark:border-neutral-700"
    x-data
    x-init="$wire.setTimezone(Intl.DateTimeFormat().resolvedOptions().timeZone)"
    data-test="dashboard-conductor-card"
>
    <div class="flex items-start justify-between gap-2">
        <div>
            <flux:heading size="lg">{{ __('Train Conductor') }}</flux:heading>
            <flux:subheading>{{ __('Who has the train') }}</flux:subheading>
        </div>

        <flux:tooltip :content="__('View the full history')">
            <flux:button
                :href="route('conductors.index')"
                wire:navigate
                variant="ghost"
                size="sm"
                icon="arrow-up-right"
                data-test="dashboard-conductor-link"
            />
        </flux:tooltip>
    </div>

    <div class="mt-4 grid flex-1 grid-cols-2 content-center">
        {{--
            Until the browser reports its zone, "today" would be guessed in UTC,
            which names the wrong day's conductor for anyone whose date has not
            turned over yet. Hold the rows back rather than show a name that is
            about to change under the reader.
        --}}
        @if ($timezone === null)
            @foreach (['today', 'tomorrow'] as $slot)
                <div
                    @class(['animate-pulse min-w-0', 'pe-4' => $slot === 'today', 'border-s border-zinc-200 ps-4 dark:border-zinc-700' => $slot === 'tomorrow'])
                    wire:key="conductor-skeleton-{{ $slot }}"
                    data-test="dashboard-conductor-skeleton"
                >
                    <div class="h-3 w-24 rounded bg-zinc-200 dark:bg-zinc-700"></div>

                    @foreach (range(1, \App\Models\ConductorAssignment::PER_DAY) as $line)
                        <div class="mt-2 flex items-center gap-2">
                            <div class="size-6 shrink-0 rounded-full bg-zinc-200 dark:bg-zinc-700"></div>
                            <div class="h-4 w-24 rounded bg-zinc-200 dark:bg-zinc-700"></div>
                        </div>
                    @endforeach
                </div>
            @endforeach
        @else
            @foreach ($this->days as $slot)
                @php($assignments = $this->assignmentsFor($slot['day']))

                <div
                    @class(['min-w-0', 'pe-4' => $slot['key'] === 'today', 'border-s border-zinc-200 ps-4 dark:border-zinc-700' => $slot['key'] === 'tomorrow'])
                    wire:key="conductor-{{ $slot['key'] }}"
                    data-test="dashboard-conductor-{{ $slot['key'] }}"
                >
                    <flux:text size="sm" class="truncate text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        {{ $slot['label'] }} · {{ $slot['day']->format('D M j') }}
                    </flux:text>

                    @if ($assignments->isEmpty())
                        <flux:text class="mt-2 text-zinc-500 dark:text-zinc-400">
                            {{ __('Nobody assigned') }}
                        </flux:text>
                    @else
                        <div class="mt-1 flex flex-col gap-1">
                            @foreach ($assignments as $assignment)
                                <div class="flex h-7 min-w-0 items-center gap-2" wire:key="conductor-{{ $slot['key'] }}-{{ $assignment->id }}">
                                    <flux:avatar
                                        size="xs"
                                        :name="$assignment->member->name"
                                        :initials="strtoupper(substr($assignment->member->name, 0, 1))"
                                    />

                                    <span class="truncate font-medium">{{ $assignment->member->name }}</span>

                                    @if ($assignment->is_mvp)
                                        <flux:badge size="sm" color="amber" icon="star" data-test="dashboard-conductor-mvp-badge">
                                            {{ __('MVP') }}
                                        </flux:badge>
                                    @endif
                                </div>
                            @endforeach

                            @for ($open = $assignments->count(); $open < \App\Models\ConductorAssignment::PER_DAY; $open++)
                                <div class="flex h-7 items-center gap-2" data-test="dashboard-conductor-open">
                                    <span class="size-6 shrink-0 rounded-full border border-dashed border-zinc-400 dark:border-zinc-500" aria-hidden="true"></span>
                                    <span class="italic text-zinc-500 dark:text-zinc-400">{{ __('Open') }}</span>
                                </div>
                            @endfor
                        </div>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
</div>
