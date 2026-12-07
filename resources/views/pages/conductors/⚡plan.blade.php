<?php

use App\Actions\Conductors\SaveWeekPlan;
use App\Models\ConductorAssignment;
use App\Models\DesertStormRegistrant;
use App\Models\Member;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plan Conductor Week')] class extends Component
{
    public int $step = 1;

    public ?string $timezone = null;

    /**
     * Desert Storm participation, keyed by member ID.
     *
     * Pre-filled from the results synced for the Friday before the planned week
     * when there are any, otherwise everyone starts ticked. Edits are not
     * persisted: they only ever narrow the candidate list for this run.
     *
     * @var array<int, bool>
     */
    public array $desertStorm = [];

    /**
     * The conductors picked from the candidates, keyed by `Y-m-d` then slot.
     *
     * Sunday's first slot is the MVP, held in `$mvpMemberId`, so Sunday only
     * carries slot 1 here; every other day carries both slots.
     *
     * @var array<string, array<int, int|null>>
     */
    public array $selections = [];

    public ?int $mvpMemberId = null;

    public function mount(): void
    {
        $this->seedDesertStorm();
    }

    /**
     * Set the active timezone from the browser and re-evaluate the week.
     */
    public function setTimezone(string $timezone): void
    {
        if ($timezone === $this->timezone || ! in_array($timezone, timezone_identifiers_list(), true)) {
            return;
        }

        $this->timezone = $timezone;
        $this->refreshWeek();
        $this->seedDesertStorm();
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
     * The Sunday the planned week opens on.
     *
     * Planning happens on a Sunday, so that is the day itself. Mid-week the wizard
     * stays on the week that opened last Sunday: the scores deciding the coming
     * week are still being earned and would all read as zero until Saturday.
     */
    #[Computed]
    public function planStart(): CarbonImmutable
    {
        return $this->today->isSunday()
            ? $this->today
            : $this->today->previous(CarbonInterface::SUNDAY);
    }

    /**
     * The Monday of the VS week whose scores decide eligibility.
     *
     * Sunday is the last day of an ISO week, so anchoring the plan's opening
     * Sunday to its own week start lands on the Monday of the week that has just
     * finished — exactly the scores entered that morning.
     */
    #[Computed]
    public function scoreWeekStart(): CarbonImmutable
    {
        return $this->planStart->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * The six days after the MVP Sunday, Monday through Saturday.
     *
     * @return array<int, CarbonImmutable>
     */
    #[Computed]
    public function conductorDays(): array
    {
        return array_map(
            fn (int $offset): CarbonImmutable => $this->planStart->addDays($offset),
            range(1, 6),
        );
    }

    /**
     * The Friday whose Desert Storm decides eligibility: the one just before the planned week.
     */
    #[Computed]
    public function desertStormDate(): CarbonImmutable
    {
        return $this->planStart->previous(CarbonInterface::FRIDAY);
    }

    /**
     * The roster members recorded playing that Friday's Desert Storm in either squad,
     * or null when no results have been synced for it.
     *
     * @return list<int>|null
     */
    #[Computed]
    public function desertStormPlayers(): ?array
    {
        $matchIds = $this->team->desertStormMatches()
            ->whereDate('match_on', $this->desertStormDate->toDateString())
            ->whereNotNull('participants_synced_at')
            ->pluck('id');

        if ($matchIds->isEmpty()) {
            return null;
        }

        return DesertStormRegistrant::query()
            ->whereIn('desert_storm_match_id', $matchIds)
            ->where('played', true)
            ->whereNotNull('member_id')
            ->pluck('member_id')
            ->all();
    }

    #[Computed]
    public function desertStormRequired(): bool
    {
        return $this->team->train_desert_storm_requirement;
    }

    /**
     * The active roster with the deciding week's score and last conducted day.
     *
     * @return EloquentCollection<int, Member>
     */
    #[Computed]
    public function roster(): EloquentCollection
    {
        return $this->team->roster()
            ->active()
            ->with(['aliases', 'scores' => fn ($query) => $query->whereDate('week_start', $this->scoreWeekStart->toDateString())])
            ->withMax('conductorAssignments', 'assigned_on')
            ->orderBy('name')
            ->get();
    }

    /**
     * Every active member measured against the train VS requirement.
     *
     * Ordered by score, highest first, so the cut-off line falls in one place in
     * the table rather than being scattered through an alphabetical roster.
     *
     * A member with no score for the week counts as zero, which still clears a
     * requirement of zero — that setting means "no requirement".
     *
     * @return array<int, array{member: Member, points: int, lastConductedOn: ?CarbonImmutable, passes: bool}>
     */
    #[Computed]
    public function rows(): array
    {
        $requirement = $this->team->train_vs_requirement;

        return $this->roster
            ->map(function (Member $member) use ($requirement): array {
                $points = $member->scores->first()?->points ?? 0;
                $lastConducted = $member->conductor_assignments_max_assigned_on;

                return [
                    'member' => $member,
                    'points' => $points,
                    'lastConductedOn' => $lastConducted ? CarbonImmutable::parse($lastConducted) : null,
                    'passes' => $points >= $requirement,
                ];
            })
            ->sortBy([
                ['points', 'desc'],
                fn (array $a, array $b): int => strcasecmp($a['member']->name, $b['member']->name),
            ])
            ->values()
            ->all();
    }

    /**
     * The members who cleared the VS requirement.
     *
     * @return array<int, array{member: Member, points: int, lastConductedOn: ?CarbonImmutable, passes: bool}>
     */
    #[Computed]
    public function eligible(): array
    {
        return array_values(array_filter($this->rows, fn (array $row): bool => $row['passes']));
    }

    /**
     * The final candidate list, longest-waiting first.
     *
     * A member who has never conducted sorts ahead of everyone: never is the
     * oldest a last turn can be.
     *
     * @return array<int, array{member: Member, points: int, lastConductedOn: ?CarbonImmutable, passes: bool}>
     */
    #[Computed]
    public function candidates(): array
    {
        $entries = collect($this->eligible);

        if ($this->desertStormRequired) {
            $entries = $entries->filter(fn (array $row): bool => (bool) ($this->desertStorm[$row['member']->id] ?? false));
        }

        return $entries
            ->sortBy([
                fn (array $a, array $b): int => ($a['lastConductedOn']?->toDateString() ?? '') <=> ($b['lastConductedOn']?->toDateString() ?? ''),
                fn (array $a, array $b): int => strcasecmp($a['member']->name, $b['member']->name),
            ])
            ->values()
            ->all();
    }

    /**
     * Conductors already on record in the planned week, grouped by `Y-m-d`.
     *
     * Within a day the MVP comes first, then the order they were recorded in,
     * which is the order their slots are pre-filled in.
     *
     * The range is fetched a day wide and narrowed in PHP: the date cast writes a
     * full timestamp, so a bare `Y-m-d` upper bound drops the final day on SQLite.
     *
     * @return Collection<string, EloquentCollection<int, ConductorAssignment>>
     */
    #[Computed]
    public function existingDays(): Collection
    {
        $planned = collect([$this->planStart, ...$this->conductorDays])
            ->map(fn (CarbonImmutable $day): string => $day->toDateString());

        return $this->team->conductorAssignments()
            ->with('member.aliases')
            ->whereBetween('assigned_on', [$this->planStart->toDateString(), $this->planStart->addDays(7)->toDateString()])
            ->orderByDesc('is_mvp')
            ->orderBy('id')
            ->get()
            ->filter(fn (ConductorAssignment $assignment): bool => $planned->contains($assignment->assigned_on->toDateString()))
            ->groupBy(fn (ConductorAssignment $assignment): string => $assignment->assigned_on->toDateString());
    }

    /**
     * How many conductors are already on record in the planned week.
     */
    #[Computed]
    public function existingCount(): int
    {
        return $this->existingDays->sum(fn (EloquentCollection $day): int => $day->count());
    }

    /**
     * Candidates not already on record somewhere in the planned week.
     */
    #[Computed]
    public function freeCandidateCount(): int
    {
        return collect($this->candidates)
            ->reject(fn (array $row): bool => $this->isScheduledThisWeek($row))
            ->count();
    }

    /**
     * Whether a candidate's latest turn already falls in the planned week.
     *
     * @param  array{member: Member, points: int, lastConductedOn: ?CarbonImmutable, passes: bool}  $row
     */
    public function isScheduledThisWeek(array $row): bool
    {
        return $row['lastConductedOn'] !== null
            && $row['lastConductedOn']->toDateString() >= $this->planStart->toDateString();
    }

    /**
     * The slots the candidates fill on each day of the week, keyed by `Y-m-d`.
     *
     * Every slot except Sunday's first, which belongs to the MVP.
     *
     * @return array<string, list<int>>
     */
    #[Computed]
    public function candidateSlots(): array
    {
        $slots = [$this->planStart->toDateString() => range(1, ConductorAssignment::PER_DAY - 1)];

        foreach ($this->conductorDays as $day) {
            $slots[$day->toDateString()] = range(0, ConductorAssignment::PER_DAY - 1);
        }

        return $slots;
    }

    /**
     * Candidate slots with no conductor on record yet.
     */
    #[Computed]
    public function openSlotCount(): int
    {
        $open = 0;

        foreach ($this->candidateSlots as $date => $slots) {
            $open += count($slots) - count($this->onRecordFor($date));
        }

        return $open;
    }

    /**
     * The members on record for a day's candidate slots, keyed by slot.
     *
     * On Sunday the MVP is set aside, since that slot is not a candidate slot.
     *
     * @return array<int, int>
     */
    public function onRecordFor(string $date): array
    {
        $assignments = $this->existingDays->get($date, collect());

        if ($date === $this->planStart->toDateString()) {
            $assignments = $assignments->reject(fn (ConductorAssignment $assignment): bool => $assignment->is_mvp);
        }

        $memberIds = $assignments->pluck('member_id')->all();
        $slots = array_slice($this->candidateSlots[$date] ?? [], 0, count($memberIds));

        return array_combine($slots, array_slice($memberIds, 0, count($slots)));
    }

    /**
     * The members offered for one slot on one day.
     *
     * That is the candidates plus whoever is already on record for the day — a
     * conductor scheduled before this plan stays selectable even if they would
     * not be a candidate now — less anyone picked elsewhere in the week.
     *
     * @return list<Member>
     */
    public function optionsFor(string $date, int $slot): array
    {
        $selections = $this->selections;

        if (is_array($selections[$date] ?? null)) {
            unset($selections[$date][$slot]);
        }

        $taken = collect($selections)->flatten()
            ->push($this->mvpMemberId)
            ->filter()
            ->map(fn (int|string $id): int => (int) $id);

        $members = collect($this->candidates)->pluck('member');

        foreach ($this->existingDays->get($date, []) as $assignment) {
            if (! $members->contains('id', $assignment->member_id)) {
                $members->push($assignment->member);
            }
        }

        return $members
            ->reject(fn (Member $member): bool => $taken->contains($member->id))
            ->values()
            ->all();
    }

    public function nextStep(): void
    {
        $target = $this->step + 1;

        // Nothing to ask on the Desert Storm step when the team does not require it.
        if ($target === 2 && ! $this->desertStormRequired) {
            $target = 3;
        }

        if ($target >= 4) {
            $this->seedSelections();
        }

        $this->step = min($target, 4);
    }

    public function previousStep(): void
    {
        $target = $this->step - 1;

        if ($target === 2 && ! $this->desertStormRequired) {
            $target = 1;
        }

        $this->step = max($target, 1);
        $this->resetValidation();
    }

    public function selectAllDesertStorm(): void
    {
        $this->setDesertStorm(true);
    }

    public function clearDesertStorm(): void
    {
        $this->setDesertStorm(false);
    }

    /**
     * Write the planned week, amending any day already on record.
     */
    public function save(SaveWeekPlan $saveWeekPlan): void
    {
        $team = $this->team;

        $memberOfTeam = ['nullable', 'integer', Rule::exists('members', 'id')->where('team_id', $team->id)];

        $rules = ['mvpMemberId' => ['required', 'integer', Rule::exists('members', 'id')->where('team_id', $team->id)]];

        /**
         * Only the week's own days and slots are read back, so a crafted payload
         * cannot schedule outside the week or past the per-day cap.
         */
        $assignments = [$this->planStart->toDateString() => [0 => $this->mvpMemberId]];

        foreach ($this->candidateSlots as $date => $slots) {
            foreach ($slots as $slot) {
                $rules["selections.{$date}.{$slot}"] = $memberOfTeam;
                $assignments[$date][$slot] = $this->selections[$date][$slot] ?? null;
            }
        }

        $this->validate($rules, [
            'mvpMemberId.required' => __('Select the MVP for Sunday.'),
            'mvpMemberId.exists' => __('Select a member of your roster.'),
            'selections.*.*.exists' => __('Select a member of your roster.'),
        ]);

        $duplicates = collect($assignments)->flatten()->filter()->map(fn (int|string $id): int => (int) $id)->duplicates();

        if ($duplicates->isNotEmpty()) {
            $this->addError('selections', __('A member can only conduct once in a week.'));

            return;
        }

        $written = $saveWeekPlan->handle($team, $this->planStart, $assignments);

        Flux::toast(variant: 'success', text: trans_choice('{1} :count conductor scheduled.|[2,*] :count conductors scheduled.', $written, ['count' => $written]));

        $this->redirectRoute('conductors.index', navigate: true);
    }

    /**
     * Tick whoever the synced results show playing that Friday.
     *
     * Without synced results, assume everyone eligible took part, leaving the user
     * to deselect the few who did not rather than tick the whole alliance every week.
     */
    private function seedDesertStorm(): void
    {
        $players = $this->desertStormPlayers;

        if ($players === null) {
            $this->setDesertStorm(true);

            return;
        }

        $this->desertStorm = collect($this->eligible)
            ->mapWithKeys(fn (array $row): array => [$row['member']->id => in_array($row['member']->id, $players, true)])
            ->all();

        unset($this->candidates);
    }

    private function setDesertStorm(bool $participated): void
    {
        $this->desertStorm = collect($this->eligible)
            ->mapWithKeys(fn (array $row): array => [$row['member']->id => $participated])
            ->all();

        unset($this->candidates);
    }

    /**
     * Fill the week: what is on record first, then the open slots.
     *
     * Conductors already on record for the week are filled in as they stand, so
     * a week planned before the second slot existed only has its gaps filled.
     * The open slots are filled from the candidate list, longest-waiting first.
     *
     * Picks the user has already made are kept as long as the member is still
     * offered for that day, so stepping back to revise Desert Storm does not
     * throw away the rest of the week.
     */
    private function seedSelections(): void
    {
        $candidateIds = collect($this->candidates)->pluck('member.id');
        $sunday = $this->existingDays->get($this->planStart->toDateString(), collect());

        $this->mvpMemberId ??= $sunday->firstWhere('is_mvp', true)?->member_id;

        $selections = [];

        foreach ($this->candidateSlots as $date => $slots) {
            $onRecord = $this->onRecordFor($date);
            $offered = $candidateIds->merge($onRecord);
            $current = $this->selections[$date] ?? $onRecord;

            foreach ($slots as $slot) {
                $pick = isset($current[$slot]) ? (int) $current[$slot] : null;
                $selections[$date][$slot] = $offered->contains($pick) ? $pick : null;
            }
        }

        $taken = collect($selections)->flatten()->push($this->mvpMemberId)->filter();

        $available = $candidateIds->reject(fn (int $id): bool => $taken->contains($id))->values();

        $next = 0;

        foreach ($selections as $date => $slots) {
            foreach ($slots as $slot => $memberId) {
                if ($memberId !== null) {
                    continue;
                }

                $selections[$date][$slot] = $available->get($next);
                $next++;
            }
        }

        $this->selections = $selections;
    }

    private function refreshWeek(): void
    {
        unset(
            $this->today,
            $this->planStart,
            $this->scoreWeekStart,
            $this->conductorDays,
            $this->roster,
            $this->rows,
            $this->eligible,
            $this->candidates,
            $this->existingDays,
            $this->existingCount,
            $this->candidateSlots,
            $this->openSlotCount,
            $this->freeCandidateCount,
            $this->desertStormDate,
            $this->desertStormPlayers,
        );
    }
}; ?>

<section class="w-full" x-data x-init="$wire.setTimezone(Intl.DateTimeFormat().resolvedOptions().timeZone)">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl">{{ __('Plan the week') }}</flux:heading>
            <flux:subheading>
                {{ __('Conductors for :start – :end', [
                    'start' => $this->planStart->format('M j'),
                    'end' => $this->planStart->addDays(6)->format('M j'),
                ]) }}
            </flux:subheading>
        </div>

        <flux:button :href="route('conductors.index')" wire:navigate variant="ghost" icon="x-mark" data-test="plan-cancel-button">
            {{ __('Cancel') }}
        </flux:button>
    </div>

    @php
        $steps = [
            1 => __('VS threshold'),
            2 => __('Desert Storm'),
            3 => __('Candidates'),
            4 => __('Assign days'),
        ];
    @endphp

    <div class="mt-6 flex flex-wrap items-center gap-2" data-test="plan-steps">
        @foreach ($steps as $number => $label)
            @continue($number === 2 && ! $this->desertStormRequired)

            <flux:badge
                size="sm"
                :color="match (true) { $step === $number => 'green', $step > $number => 'blue', default => 'zinc' }"
                :icon="$step > $number ? 'check' : null"
                data-test="plan-step-{{ $number }}"
            >
                {{ $number }}. {{ $label }}
            </flux:badge>
        @endforeach
    </div>

    {{-- Step 1: who clears the VS requirement --}}
    @if ($step === 1)
        <div class="mt-6" data-test="plan-threshold-step">
            <flux:text class="text-zinc-500 dark:text-zinc-400">
                {{ $this->team->train_vs_requirement > 0
                    ? __('Scores for :start – :end measured against the :points point requirement.', [
                        'start' => $this->scoreWeekStart->format('M j'),
                        'end' => $this->scoreWeekStart->addDays(5)->format('M j'),
                        'points' => number_format($this->team->train_vs_requirement),
                    ])
                    : __('No train VS requirement is set, so the whole active roster is eligible.') }}
            </flux:text>

            @if ($this->roster->isEmpty())
                <div class="mt-4 rounded-lg border border-dashed border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="plan-roster-empty">
                    <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No active members to plan with.') }}</flux:text>
                </div>
            @else
                <div class="mt-4 overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
                                <th class="px-4 py-3 text-left font-medium">{{ __('Member') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('VS Score') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Eligible') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->rows as $row)
                                <tr class="border-b border-zinc-100 last:border-0 dark:border-zinc-800" wire:key="threshold-{{ $row['member']->id }}" data-test="plan-threshold-row">
                                    <td class="px-4 py-2">
                                        <div class="flex items-center gap-3">
                                            <flux:avatar size="sm" :name="$row['member']->name" :initials="strtoupper(substr($row['member']->name, 0, 1))" />
                                            <span class="font-medium">{{ $row['member']->name }}</span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ number_format($row['points']) }}</td>
                                    <td class="px-4 py-2">
                                        <div class="flex justify-end">
                                            <flux:badge size="sm" :color="$row['passes'] ? 'green' : 'red'" data-test="plan-threshold-badge">
                                                {{ $row['passes'] ? __('Pass') : __('Below') }}
                                            </flux:badge>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="mt-4 flex items-center justify-between">
                <flux:text class="text-zinc-500 dark:text-zinc-400" data-test="plan-eligible-count">
                    {{ trans_choice('{1} :count member clears the requirement.|[2,*] :count members clear the requirement.', count($this->eligible), ['count' => count($this->eligible)]) }}
                </flux:text>

                <flux:button variant="primary" icon-trailing="arrow-right" wire:click="nextStep" data-test="plan-next-button">
                    {{ __('Next') }}
                </flux:button>
            </div>
        </div>

    {{-- Step 2: who took part in Desert Storm --}}
    @elseif ($step === 2)
        <div class="mt-6" data-test="plan-desert-storm-step">
            <div class="flex items-center justify-between">
                <flux:text class="text-zinc-500 dark:text-zinc-400">
                    {{ $this->desertStormPlayers === null
                        ? __('Untick anyone who sat Desert Storm out.')
                        : __('Ticked from the synced results for :date. Adjust anyone the game missed.', ['date' => $this->desertStormDate->format('D M j')]) }}
                </flux:text>

                <div class="flex items-center gap-2">
                    <flux:button size="sm" variant="ghost" wire:click="selectAllDesertStorm" data-test="plan-desert-storm-all">
                        {{ __('Select all') }}
                    </flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="clearDesertStorm" data-test="plan-desert-storm-none">
                        {{ __('Select none') }}
                    </flux:button>
                </div>
            </div>

            <div class="mt-4 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                @forelse ($this->eligible as $row)
                    <div class="flex items-center justify-between px-4 py-3" wire:key="ds-{{ $row['member']->id }}" data-test="plan-desert-storm-row">
                        <flux:checkbox
                            wire:model.live="desertStorm.{{ $row['member']->id }}"
                            :label="$row['member']->name"
                            data-test="plan-desert-storm-checkbox-{{ $row['member']->id }}"
                        />

                        <flux:text class="tabular-nums text-zinc-500 dark:text-zinc-400">{{ number_format($row['points']) }}</flux:text>
                    </div>
                @empty
                    <div class="px-4 py-8 text-center" data-test="plan-desert-storm-empty">
                        <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('Nobody cleared the VS requirement.') }}</flux:text>
                    </div>
                @endforelse
            </div>

            <div class="mt-4 flex items-center justify-between">
                <flux:button variant="filled" icon="arrow-left" wire:click="previousStep" data-test="plan-back-button">
                    {{ __('Back') }}
                </flux:button>

                <flux:button variant="primary" icon-trailing="arrow-right" wire:click="nextStep" data-test="plan-next-button">
                    {{ __('Next') }}
                </flux:button>
            </div>
        </div>

    {{-- Step 3: the candidate list, longest wait first --}}
    @elseif ($step === 3)
        <div class="mt-6" data-test="plan-candidates-step">
            <flux:text class="text-zinc-500 dark:text-zinc-400">
                {{ __('Candidates in order of how long since they last had the train.') }}
            </flux:text>

            @if ($this->freeCandidateCount < $this->openSlotCount)
                <flux:callout variant="warning" class="mt-4" icon="exclamation-triangle" data-test="plan-candidates-short">
                    <flux:callout.heading>{{ __('Fewer candidates than open slots') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ trans_choice(
                            '{0} No member is free to conduct, so every open slot will be left unassigned.|{1} Only :count member is free for :open open slots, so some will be left unassigned.|[2,*] Only :count members are free for :open open slots, so some will be left unassigned.',
                            $this->freeCandidateCount,
                            ['count' => $this->freeCandidateCount, 'open' => $this->openSlotCount],
                        ) }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            <div class="mt-4 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                @forelse ($this->candidates as $index => $row)
                    <div class="flex items-center justify-between px-4 py-3" wire:key="candidate-{{ $row['member']->id }}" data-test="plan-candidate-row">
                        <div class="flex items-center gap-3">
                            <span class="w-6 text-right text-sm text-zinc-500 tabular-nums dark:text-zinc-400">{{ $index + 1 }}</span>
                            <flux:avatar size="sm" :name="$row['member']->name" :initials="strtoupper(substr($row['member']->name, 0, 1))" />
                            <span class="font-medium">{{ $row['member']->name }}</span>
                        </div>

                        @if ($this->isScheduledThisWeek($row))
                            <flux:badge size="sm" color="blue" data-test="plan-candidate-scheduled">
                                {{ __('Already on :date', ['date' => $row['lastConductedOn']->format('D M j')]) }}
                            </flux:badge>
                        @else
                            <flux:badge size="sm" :color="$row['lastConductedOn'] ? 'zinc' : 'amber'" data-test="plan-candidate-last-conducted">
                                {{ $row['lastConductedOn'] ? __('Last on :date', ['date' => $row['lastConductedOn']->format('M j, Y')]) : __('Never conducted') }}
                            </flux:badge>
                        @endif
                    </div>
                @empty
                    <div class="px-4 py-8 text-center" data-test="plan-candidates-empty">
                        <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No candidates for this week.') }}</flux:text>
                    </div>
                @endforelse
            </div>

            <div class="mt-4 flex items-center justify-between">
                <flux:button variant="filled" icon="arrow-left" wire:click="previousStep" data-test="plan-back-button">
                    {{ __('Back') }}
                </flux:button>

                <flux:button variant="primary" icon-trailing="arrow-right" wire:click="nextStep" data-test="plan-next-button">
                    {{ __('Next') }}
                </flux:button>
            </div>
        </div>

    {{-- Step 4: pick the MVP and confirm the candidate slots --}}
    @else
        <form wire:submit="save" class="mt-6" data-test="plan-assign-step">
            @if ($this->existingCount > 0)
                <flux:callout variant="secondary" class="mb-4" icon="information-circle" data-test="plan-existing-warning">
                    <flux:callout.heading>{{ __('This week is already partly scheduled') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ trans_choice(
                            '{1} :count conductor already on record is filled in below. Clearing a slot removes it when you save.|[2,*] :count conductors already on record are filled in below. Clearing a slot removes them when you save.',
                            $this->existingCount,
                            ['count' => $this->existingCount],
                        ) }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                <div class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center" data-test="plan-mvp-row">
                    <div class="flex w-48 shrink-0 items-center gap-2">
                        <span class="font-medium">{{ $this->planStart->format('D M j') }}</span>
                        <flux:badge size="sm" color="amber" icon="star">{{ __('MVP') }}</flux:badge>
                    </div>

                    <div class="grid flex-1 gap-3 sm:grid-cols-2">
                        <flux:select
                            variant="combobox"
                            wire:model.live="mvpMemberId"
                            :placeholder="__('Select the MVP')"
                            :empty="__('No members match that name.')"
                            clearable
                            data-test="plan-mvp-select"
                        >
                            @foreach ($this->roster as $member)
                                <x-member-option :member="$member" />
                            @endforeach
                        </flux:select>

                        @php($sunday = $this->planStart->toDateString())

                        @foreach ($this->candidateSlots[$sunday] as $slot)
                            <flux:select
                                variant="combobox"
                                wire:model.live="selections.{{ $sunday }}.{{ $slot }}"
                                wire:key="day-{{ $sunday }}-{{ $slot }}"
                                :placeholder="__('Leave unassigned')"
                                :empty="__('No candidates match that name.')"
                                clearable
                                data-test="plan-day-select-{{ $sunday }}-{{ $slot }}"
                            >
                                @foreach ($this->optionsFor($sunday, $slot) as $member)
                                    <x-member-option :member="$member" />
                                @endforeach
                            </flux:select>
                        @endforeach
                    </div>
                </div>

                @foreach ($this->conductorDays as $day)
                    @php($date = $day->toDateString())

                    <div class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center" wire:key="day-{{ $date }}" data-test="plan-day-row">
                        <div class="w-48 shrink-0">
                            <span class="font-medium">{{ $day->format('D M j') }}</span>
                        </div>

                        <div class="grid flex-1 gap-3 sm:grid-cols-2">
                            @foreach ($this->candidateSlots[$date] as $slot)
                                <flux:select
                                    variant="combobox"
                                    wire:model.live="selections.{{ $date }}.{{ $slot }}"
                                    wire:key="day-{{ $date }}-{{ $slot }}"
                                    :placeholder="__('Leave unassigned')"
                                    :empty="__('No candidates match that name.')"
                                    clearable
                                    data-test="plan-day-select-{{ $date }}-{{ $slot }}"
                                >
                                    @foreach ($this->optionsFor($date, $slot) as $member)
                                        <x-member-option :member="$member" />
                                    @endforeach
                                </flux:select>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <flux:error name="selections" />

            <div class="mt-4 flex items-center justify-between">
                <flux:button type="button" variant="filled" icon="arrow-left" wire:click="previousStep" data-test="plan-back-button">
                    {{ __('Back') }}
                </flux:button>

                <flux:button variant="primary" type="submit" icon="check" data-test="plan-save-button">
                    {{ __('Save the week') }}
                </flux:button>
            </div>
        </form>
    @endif
</section>
