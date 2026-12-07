<?php

use App\Actions\Conductors\CreateConductorAssignment;
use App\Actions\Conductors\DeleteConductorAssignment;
use App\Actions\Conductors\UpdateConductorAssignment;
use App\Models\ConductorAssignment;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Train Conductor')] class extends Component
{
    use WithPagination;

    public ?int $memberId = null;

    public string $assignedOn = '';

    public bool $isMvp = false;

    public ?int $editingId = null;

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

        unset($this->today, $this->currentWeekStart, $this->weeks);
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
     * Badge color for a scheduled day: green for today, yellow for anything
     * still upcoming, zinc for days already run.
     *
     * Calendar dates are compared as `Y-m-d` strings rather than as instants
     * because `assigned_on` hydrates at midnight UTC while today is midnight in
     * the viewer's zone, so the same day is two different moments.
     */
    public function dayColor(CarbonImmutable $assignedOn): string
    {
        $date = $assignedOn->toDateString();
        $today = $this->today->toDateString();

        return match (true) {
            $date === $today => 'green',
            $date > $today => 'yellow',
            default => 'zinc',
        };
    }

    /**
     * The Sunday the current Train Week opened on, in the viewer's timezone.
     */
    #[Computed]
    public function currentWeekStart(): CarbonImmutable
    {
        return $this->today->isSunday()
            ? $this->today
            : $this->today->previous(CarbonInterface::SUNDAY);
    }

    /**
     * The days with a conductor on record, newest first, two Train Weeks a page.
     *
     * Paging by day rather than by assignment keeps a day's two conductors on
     * the same page. Grouping, not `distinct`, is what lets the paginator count
     * days correctly.
     *
     * @return LengthAwarePaginator<int, object{assigned_on: string}>
     */
    #[Computed]
    public function days(): LengthAwarePaginator
    {
        return $this->team->conductorAssignments()
            ->toBase()
            ->select('assigned_on')
            ->groupBy('assigned_on')
            ->orderByDesc('assigned_on')
            ->paginate(14);
    }

    /**
     * The page's days grouped into Train Weeks, newest first.
     *
     * Each day carries its conductors, MVP first, and whether it still has room
     * for a second one worth offering: only from the current Train Week onward,
     * since past weeks were run with a single conductor.
     *
     * @return list<array{start: CarbonImmutable, days: list<array{date: CarbonImmutable, assignments: EloquentCollection<int, ConductorAssignment>, canAddSecond: bool}>}>
     */
    #[Computed]
    public function weeks(): array
    {
        $rawDates = collect($this->days->items())->pluck('assigned_on');

        $assignments = $this->team->conductorAssignments()
            ->with('member')
            ->whereIn('assigned_on', $rawDates)
            ->orderByDesc('is_mvp')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ConductorAssignment $assignment): string => $assignment->assigned_on->toDateString());

        $currentWeekStart = $this->currentWeekStart->toDateString();
        $weeks = [];

        foreach ($rawDates as $rawDate) {
            $date = CarbonImmutable::parse($rawDate)->startOfDay();
            $start = $date->isSunday() ? $date : $date->previous(CarbonInterface::SUNDAY);
            $dayAssignments = $assignments->get($date->toDateString(), new EloquentCollection);

            $weeks[$start->toDateString()] ??= ['start' => $start, 'days' => []];
            $weeks[$start->toDateString()]['days'][] = [
                'date' => $date,
                'assignments' => $dayAssignments,
                'canAddSecond' => $dayAssignments->count() < ConductorAssignment::PER_DAY
                    && $date->toDateString() >= $currentWeekStart,
            ];
        }

        return array_values($weeks);
    }

    /**
     * Get the members that can be picked as conductor.
     *
     * The roster is limited to members still in the alliance, plus whoever is
     * already on the assignment being edited so a historical row can be saved
     * again without silently swapping a departed member out.
     *
     * @return Collection<int, \App\Models\Member>
     */
    #[Computed]
    public function members(): Collection
    {
        $members = $this->team->roster()->active()->with('aliases')->get();

        if ($this->memberId !== null && ! $members->contains('id', $this->memberId)) {
            $assigned = $this->team->roster()->with('aliases')->find($this->memberId);

            if ($assigned !== null) {
                $members->push($assigned);
            }
        }

        return $members->sortBy('name')->values();
    }

    /**
     * Open the form, on the given day when adding a second conductor to it.
     */
    public function addAssignment(?string $date = null): void
    {
        $this->resetForm();

        $this->assignedOn = $date !== null && CarbonImmutable::hasFormat($date, 'Y-m-d')
            ? $date
            : $this->today->toDateString();

        Flux::modal('conductor-form')->show();
    }

    public function editAssignment(int $id): void
    {
        $assignment = $this->team->conductorAssignments()->findOrFail($id);

        $this->editingId = $assignment->id;
        $this->memberId = $assignment->member_id;
        $this->assignedOn = $assignment->assigned_on->toDateString();
        $this->isMvp = $assignment->is_mvp;

        Flux::modal('conductor-form')->show();
    }

    /**
     * Record or amend a conductor for a day.
     *
     * A day holds up to two conductors, each a different member. Both rules are
     * checked with `whereDate` rather than `Rule::unique` because the date column
     * round-trips as a full datetime on SQLite, which a plain equality comparison
     * would miss.
     */
    public function saveAssignment(CreateConductorAssignment $createAssignment, UpdateConductorAssignment $updateAssignment): void
    {
        $team = $this->team;

        $validated = $this->validate([
            'memberId' => [
                'required', 'integer',
                Rule::exists('members', 'id')->where('team_id', $team->id),
            ],
            'assignedOn' => [
                'required', 'date',
                function (string $attribute, mixed $value, \Closure $fail) use ($team) {
                    $sameDay = $team->conductorAssignments()
                        ->whereDate('assigned_on', $value)
                        ->when($this->editingId !== null, fn ($query) => $query->whereKeyNot($this->editingId))
                        ->pluck('member_id');

                    if ($sameDay->contains($this->memberId)) {
                        $fail(__('That member is already conducting that day.'));
                    } elseif ($sameDay->count() >= ConductorAssignment::PER_DAY) {
                        $fail(__('That day already has :count conductors.', ['count' => ConductorAssignment::PER_DAY]));
                    }
                },
            ],
        ], [
            'memberId.exists' => __('Select a member of your roster.'),
        ], [
            'memberId' => __('conductor'),
            'assignedOn' => __('date'),
        ]);

        $member = $team->roster()->findOrFail($validated['memberId']);
        $assignedOn = CarbonImmutable::parse($validated['assignedOn']);

        if ($this->editingId !== null) {
            $assignment = $team->conductorAssignments()->findOrFail($this->editingId);
            $updateAssignment->handle($assignment, $member, $assignedOn, $this->isMvp);
            $message = __('Assignment updated.');
        } else {
            $createAssignment->handle($team, $member, $assignedOn, $this->isMvp);
            $message = __('Conductor assigned.');
        }

        unset($this->days, $this->weeks);
        $this->resetForm();

        Flux::modal('conductor-form')->close();
        Flux::toast(variant: 'success', text: $message);
    }

    public function deleteAssignment(int $id, DeleteConductorAssignment $deleteAssignment): void
    {
        $assignment = $this->team->conductorAssignments()->findOrFail($id);

        $deleteAssignment->handle($assignment);

        unset($this->days, $this->weeks);

        Flux::toast(variant: 'success', text: __('Assignment removed.'));
    }

    private function resetForm(): void
    {
        $this->reset('memberId', 'assignedOn', 'isMvp', 'editingId');
        $this->resetValidation();
        unset($this->members);
    }
}; ?>

<section class="w-full" x-data x-init="$wire.setTimezone(Intl.DateTimeFormat().resolvedOptions().timeZone)">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl">{{ __('Train Conductor') }}</flux:heading>
            <flux:subheading>{{ __('A history of who conducted the train each day') }}</flux:subheading>
        </div>

        <div class="flex items-center gap-2">
            <flux:button
                :href="route('conductors.plan')"
                wire:navigate
                variant="filled"
                icon="calendar-days"
                data-test="conductor-plan-button"
            >
                {{ __('Plan week') }}
            </flux:button>

            <flux:button variant="primary" icon="plus" wire:click="addAssignment" data-test="conductor-add-button">
                {{ __('Assign conductor') }}
            </flux:button>
        </div>
    </div>

    <div class="mt-6">
        @if ($this->days->isNotEmpty())
            <flux:table :paginate="$this->days">
                <flux:table.columns>
                    <flux:table.column>{{ __('Date') }}</flux:table.column>
                    <flux:table.column>{{ __('Day') }}</flux:table.column>
                    <flux:table.column>{{ __('Conductors') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->weeks as $week)
                        <flux:table.row :key="'week-'.$week['start']->toDateString()" class="bg-zinc-50 dark:bg-zinc-800/50" data-test="conductor-week-divider">
                            <flux:table.cell colspan="3">
                                <span class="font-semibold text-zinc-800 dark:text-white">{{ __('Week of :date', ['date' => $week['start']->format('M j')]) }}</span>
                                <span class="ms-3 text-zinc-500 dark:text-zinc-400">{{ __('Sun :start – Sat :end', ['start' => $week['start']->format('M j'), 'end' => $week['start']->addDays(6)->format('M j')]) }}</span>
                            </flux:table.cell>
                        </flux:table.row>

                        @foreach ($week['days'] as $day)
                            <flux:table.row :key="'day-'.$day['date']->toDateString()" data-test="conductor-day-row">
                                <flux:table.cell class="whitespace-nowrap">{{ $day['date']->format('M j, Y') }}</flux:table.cell>

                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$this->dayColor($day['date'])" data-test="conductor-day-badge">
                                        {{ $day['date']->format('l') }}
                                    </flux:badge>
                                </flux:table.cell>

                                <flux:table.cell class="w-full">
                                    <div class="grid gap-x-6 gap-y-1 sm:grid-cols-2">
                                        @foreach ($day['assignments'] as $assignment)
                                            <div class="flex min-w-0 items-center gap-2" wire:key="assignment-{{ $assignment->id }}" data-test="conductor-row">
                                                <flux:avatar
                                                    size="xs"
                                                    :name="$assignment->member->name"
                                                    :initials="strtoupper(substr($assignment->member->name, 0, 1))"
                                                />

                                                <span class="truncate font-medium text-zinc-800 dark:text-white">{{ $assignment->member->name }}</span>

                                                @if ($assignment->is_mvp)
                                                    <flux:badge size="sm" color="amber" icon="star" data-test="conductor-mvp-badge">
                                                        {{ __('MVP') }}
                                                    </flux:badge>
                                                @endif

                                                <div class="ms-auto flex shrink-0 items-center">
                                                    <flux:tooltip :content="__('Edit assignment')">
                                                        <flux:button
                                                            variant="ghost"
                                                            size="sm"
                                                            icon="pencil"
                                                            :aria-label="__('Edit :name', ['name' => $assignment->member->name])"
                                                            wire:click="editAssignment({{ $assignment->id }})"
                                                            data-test="conductor-edit-button"
                                                        />
                                                    </flux:tooltip>

                                                    <flux:tooltip :content="__('Remove assignment')">
                                                        <flux:button
                                                            variant="ghost"
                                                            size="sm"
                                                            icon="trash"
                                                            :aria-label="__('Remove :name', ['name' => $assignment->member->name])"
                                                            wire:click="deleteAssignment({{ $assignment->id }})"
                                                            wire:confirm="{{ __('Remove :name from :date?', ['name' => $assignment->member->name, 'date' => $assignment->assigned_on->format('M j, Y')]) }}"
                                                            data-test="conductor-remove-button"
                                                        />
                                                    </flux:tooltip>
                                                </div>
                                            </div>
                                        @endforeach

                                        @if ($day['canAddSecond'])
                                            <div>
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="plus"
                                                    class="border border-dashed border-zinc-400 dark:border-zinc-500"
                                                    wire:click="addAssignment('{{ $day['date']->toDateString() }}')"
                                                    data-test="conductor-add-second-button"
                                                >
                                                    {{ __('Add second') }}
                                                </flux:button>
                                            </div>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @else
            <div class="rounded-lg border border-dashed border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="conductors-empty">
                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No conductors assigned yet. Record your first day.') }}</flux:text>
            </div>
        @endif
    </div>

    <flux:modal name="conductor-form" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
        <form wire:submit="saveAssignment" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId ? __('Edit assignment') : __('Assign conductor') }}
                </flux:heading>
                <flux:subheading>{{ __('Record the member conducting the train on a given day.') }}</flux:subheading>
            </div>

            <div class="space-y-4">
                <flux:select
                    variant="combobox"
                    wire:model="memberId"
                    :label="__('Conductor')"
                    :placeholder="__('Select a member')"
                    :empty="__('No members match that name.')"
                    clearable
                    data-test="conductor-member-select"
                >
                    @foreach ($this->members as $member)
                        <x-member-option :member="$member" />
                    @endforeach
                </flux:select>

                <flux:date-picker wire:model="assignedOn" :label="__('Date')" with-today data-test="conductor-date-picker" />

                <flux:checkbox
                    wire:model="isMvp"
                    :label="__('MVP')"
                    :description="__('Mark this conductor as the most valuable player for the week.')"
                    data-test="conductor-mvp-checkbox"
                />
            </div>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="conductor-save-button">
                    {{ $editingId ? __('Save changes') : __('Assign conductor') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
