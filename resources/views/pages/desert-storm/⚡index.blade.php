<?php

use App\Actions\DesertStorm\ResetDesertStormLineup;
use App\Actions\DesertStorm\StartDesertStormSync;
use App\Enums\DesertStormRole;
use App\Enums\DesertStormSquad;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\DesertStormMatch;
use App\Models\DesertStormRegistrant;
use App\Models\Import;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Desert Storm')] class extends Component
{
    /**
     * How many earlier matches the miss count looks back over.
     */
    private const int MISS_WINDOW = 4;

    #[Url]
    public string $squad = 'a';

    #[Url(as: 'match')]
    public string $matchOn = '';

    /**
     * Slot names as typed, keyed by position.
     *
     * @var array<int, string>
     */
    public array $names = [];

    /**
     * The registrant placed in each slot, keyed by position.
     *
     * @var array<int, int|string|null>
     */
    public array $players = [];

    public function mount(): void
    {
        if (DesertStormSquad::tryFrom($this->squad) === null) {
            $this->squad = DesertStormSquad::A->value;
        }

        if (! $this->isDate($this->matchOn)) {
            $this->matchOn = DesertStormMatch::upcomingMatchDate(now())->toDateString();
        }

        $this->openLineup();
    }

    public function updatedSquad(): void
    {
        if (DesertStormSquad::tryFrom($this->squad) === null) {
            $this->squad = DesertStormSquad::A->value;
        }

        $this->openLineup();
    }

    public function updatedMatchOn(): void
    {
        if (! $this->isDate($this->matchOn)) {
            $this->matchOn = DesertStormMatch::upcomingMatchDate(now())->toDateString();
        }

        $this->openLineup();
    }

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function squadEnum(): DesertStormSquad
    {
        return DesertStormSquad::from($this->squad);
    }

    #[Computed]
    public function matchDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->matchOn);
    }

    #[Computed]
    public function upcomingDate(): CarbonImmutable
    {
        return DesertStormMatch::upcomingMatchDate(now());
    }

    /**
     * Every Friday on record for the team, plus the upcoming one, newest first.
     *
     * @return list<CarbonImmutable>
     */
    #[Computed]
    public function matchDates(): array
    {
        return $this->team->desertStormMatches()
            ->pluck('match_on')
            ->map(fn ($date): string => CarbonImmutable::parse($date)->toDateString())
            ->push($this->upcomingDate->toDateString(), $this->matchOn)
            ->unique()
            ->sortDesc()
            ->map(fn (string $date): CarbonImmutable => CarbonImmutable::parse($date))
            ->values()
            ->all();
    }

    /**
     * The selected squad's match on the selected Friday, if anything is recorded for it.
     */
    #[Computed]
    public function match(): ?DesertStormMatch
    {
        return $this->team->desertStormMatches()
            ->where('squad', $this->squad)
            ->whereDate('match_on', $this->matchOn)
            ->with(['registrants.member', 'slots'])
            ->first();
    }

    /**
     * The Friday before the selected one that the team has a match on record for.
     */
    #[Computed]
    public function previousDate(): ?CarbonImmutable
    {
        $date = $this->team->desertStormMatches()
            ->whereDate('match_on', '<', $this->matchOn)
            ->max('match_on');

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    /**
     * The selected squad's previous match, with its lineup.
     */
    #[Computed]
    public function previous(): ?DesertStormMatch
    {
        if ($this->previousDate === null) {
            return null;
        }

        return $this->team->desertStormMatches()
            ->where('squad', $this->squad)
            ->whereDate('match_on', $this->previousDate->toDateString())
            ->with(['registrants', 'slots.registrant'])
            ->first();
    }

    /**
     * Last week's registrations in either squad, keyed by player uid.
     *
     * Both squads count, so a player who moved from Team A to Team B is not "new".
     *
     * @return Collection<string, DesertStormRegistrant>
     */
    #[Computed]
    public function lastWeek(): Collection
    {
        if ($this->previousDate === null) {
            return collect();
        }

        return $this->registrantsOn([$this->previousDate->toDateString()])->keyBy('uid');
    }

    /**
     * How many of the last few matches with results each player missed, keyed by uid.
     *
     * @return Collection<string, int>
     */
    #[Computed]
    public function missCounts(): Collection
    {
        $dates = $this->team->desertStormMatches()
            ->whereNotNull('participants_synced_at')
            ->whereDate('match_on', '<', $this->matchOn)
            ->distinct()
            ->orderByDesc('match_on')
            ->limit(self::MISS_WINDOW)
            ->pluck('match_on')
            ->map(fn ($date): string => CarbonImmutable::parse($date)->toDateString())
            ->all();

        return $this->registrantsOn($dates)
            ->where('played', false)
            ->countBy('uid');
    }

    /**
     * This week's starters, strongest first.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    #[Computed]
    public function starters(): Collection
    {
        return ($this->match?->registrants ?? collect())
            ->where('role', DesertStormRole::Starter)
            ->sortByDesc('hero_power')
            ->values();
    }

    /**
     * This week's substitutes, strongest first.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    #[Computed]
    public function subs(): Collection
    {
        return ($this->match?->registrants ?? collect())
            ->where('role', DesertStormRole::Sub)
            ->sortByDesc('hero_power')
            ->values();
    }

    /**
     * Starters the lineup has not given a slot.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    #[Computed]
    public function unplaced(): Collection
    {
        $placed = $this->placedIds();

        return $this->starters->reject(fn (DesertStormRegistrant $starter): bool => in_array($starter->id, $placed, true))->values();
    }

    /**
     * Last week's players in this squad who have not registered for this match in either squad.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    #[Computed]
    public function notSignedUp(): Collection
    {
        if ($this->previous === null || ! $this->match?->hasRegistrants()) {
            return collect();
        }

        $registered = $this->registrantsOn([$this->matchOn])->pluck('uid')->all();

        return $this->previous->registrants
            ->whereNotNull('role')
            ->reject(fn (DesertStormRegistrant $registrant): bool => in_array($registrant->uid, $registered, true))
            ->sortByDesc('hero_power')
            ->values();
    }

    /**
     * Last week's players in this squad who did not fill a slot, strongest first.
     *
     * @return Collection<int, DesertStormRegistrant>
     */
    #[Computed]
    public function previousBench(): Collection
    {
        if ($this->previous === null) {
            return collect();
        }

        $slotted = $this->previous->slots->pluck('desert_storm_registrant_id')->filter()->all();

        return $this->previous->registrants
            ->reject(fn (DesertStormRegistrant $registrant): bool => in_array($registrant->id, $slotted, true))
            ->sortBy([
                fn (DesertStormRegistrant $a, DesertStormRegistrant $b): int => ($a->role === DesertStormRole::Starter ? 0 : 1) <=> ($b->role === DesertStormRole::Starter ? 0 : 1),
                fn (DesertStormRegistrant $a, DesertStormRegistrant $b): int => $b->hero_power <=> $a->hero_power,
            ])
            ->values();
    }

    /**
     * Whether the team has a bound game account to sync from.
     */
    #[Computed]
    public function canSync(): bool
    {
        return StartDesertStormSync::canSync($this->team);
    }

    /**
     * The most recent sync of each kind, keyed by import type value.
     *
     * @return Collection<string, Import>
     */
    #[Computed]
    public function latestSyncs(): Collection
    {
        return collect([ImportType::DesertStormRegistrants, ImportType::DesertStormResults])
            ->mapWithKeys(fn (ImportType $type): array => [
                $type->value => $this->team->imports()->where('type', $type)->latest('id')->first(),
            ])
            ->filter();
    }

    /**
     * The lineup as plain text, ready to paste into alliance chat.
     */
    #[Computed]
    public function lineupText(): string
    {
        $starters = $this->starters->keyBy('id');

        $lines = [__(':squad — :date', ['squad' => $this->squadEnum->label(), 'date' => $this->matchDate->format('D M j')])];

        foreach ($this->names as $position => $name) {
            $player = $starters->get((int) ($this->players[$position] ?? 0));
            $lines[] = "{$name} — ".($player?->name ?? __('(open)'));
        }

        if ($this->subs->isNotEmpty()) {
            $lines[] = '';
            $lines[] = __('Subs: :names', ['names' => $this->subs->pluck('name')->implode(', ')]);
        }

        return implode("\n", $lines);
    }

    /**
     * Badges describing how a registrant compares with last week.
     *
     * @return list<array{label: string, color: string}>
     */
    public function planBadges(DesertStormRegistrant $registrant): array
    {
        if ($this->previousDate === null) {
            return [];
        }

        $last = $this->lastWeek->get($registrant->uid);
        $badges = [];

        if ($last === null) {
            $badges[] = ['label' => __('New'), 'color' => 'blue'];
        } else {
            if ($last->missed()) {
                $badges[] = ['label' => __('Missed last week'), 'color' => 'red'];
            }

            if ($last->role !== null && $registrant->role !== null && $last->role !== $registrant->role) {
                $badges[] = $registrant->role === DesertStormRole::Starter
                    ? ['label' => __('Sub → Starter'), 'color' => 'green']
                    : ['label' => __('Starter → Sub'), 'color' => 'amber'];
            }

            $lastSquad = $last->match->squad;

            if ($lastSquad !== $this->squadEnum) {
                $badges[] = ['label' => __('From :squad', ['squad' => $lastSquad->label()]), 'color' => 'zinc'];
            }
        }

        $misses = $this->missCounts->get($registrant->uid, 0);

        if ($misses >= 2) {
            $badges[] = ['label' => __('Missed :count of last :window', ['count' => $misses, 'window' => self::MISS_WINDOW]), 'color' => 'red'];
        }

        return $badges;
    }

    /**
     * Badges describing how a registrant did in a match with results.
     *
     * @return list<array{label: string, color: string}>
     */
    public function resultBadges(DesertStormRegistrant $registrant): array
    {
        if ($registrant->played === null) {
            return [];
        }

        if ($registrant->missed()) {
            return [['label' => __('Missed'), 'color' => 'red']];
        }

        $badges = [];

        if ($registrant->role === DesertStormRole::Sub) {
            $badges[] = ['label' => __('Subbed in'), 'color' => 'green'];
        }

        if ((int) $registrant->score === 0) {
            $badges[] = ['label' => __('0 pts'), 'color' => 'amber'];
        }

        return $badges;
    }

    /**
     * Format a power figure the way the game abbreviates it.
     */
    public function power(int $value): string
    {
        return match (true) {
            $value >= 1_000_000_000 => number_format($value / 1_000_000_000, 2).'B',
            $value >= 1_000_000 => number_format($value / 1_000_000, 1).'M',
            $value >= 1_000 => number_format($value / 1_000, 1).'K',
            default => (string) $value,
        };
    }

    /**
     * Save a slot's name as it is typed. A cleared name falls back to "Slot N".
     */
    public function updatedNames(mixed $value, string $key): void
    {
        $position = (int) $key;
        $slot = $this->match?->slots->firstWhere('position', $position);

        if ($slot === null) {
            return;
        }

        $name = mb_substr(trim((string) $value), 0, 60);
        $name = $name === '' ? "Slot {$position}" : $name;

        $slot->update(['name' => $name]);
        $this->names[$position] = $name;

        unset($this->lineupText);
    }

    /**
     * Save a slot's player as it is picked.
     *
     * Only this match's in-game starters can be placed, each in one slot at most.
     */
    public function updatedPlayers(mixed $value, string $key): void
    {
        $position = (int) $key;
        $slot = $this->match?->slots->firstWhere('position', $position);

        if ($slot === null) {
            return;
        }

        $registrantId = filled($value) ? (int) $value : null;

        if ($registrantId !== null) {
            $isStarter = $this->starters->contains('id', $registrantId);
            $takenElsewhere = collect($this->players)->except($position)->contains(fn ($id): bool => (int) $id === $registrantId);

            if (! $isStarter || $takenElsewhere) {
                $this->players[$position] = $slot->desert_storm_registrant_id;
                Flux::toast(variant: 'danger', text: $isStarter ? __('That starter already has a slot.') : __('Only this week\'s starters can be placed.'));

                return;
            }
        }

        $slot->update(['desert_storm_registrant_id' => $registrantId]);
        $this->players[$position] = $registrantId;

        unset($this->unplaced, $this->lineupText);
    }

    /**
     * Throw away this week's player picks and apply the suggested lineup again.
     */
    public function resetToSuggestion(ResetDesertStormLineup $reset): void
    {
        if (! $this->match?->hasRegistrants()) {
            return;
        }

        $reset->handle($this->match);

        $this->openLineup();

        Flux::toast(variant: 'success', text: __('Lineup reset to the suggestion.'));
    }

    public function syncRegistrants(StartDesertStormSync $startSync): void
    {
        $this->startSync($startSync, ImportType::DesertStormRegistrants);
    }

    public function syncResults(StartDesertStormSync $startSync): void
    {
        $this->startSync($startSync, ImportType::DesertStormResults);
    }

    /**
     * Reload the page's data, for polling while a sync runs.
     */
    public function refreshData(): void
    {
        $this->openLineup();
    }

    /**
     * Queue a sync from the game, unless one of the same kind is already running.
     */
    private function startSync(StartDesertStormSync $startSync, ImportType $type): void
    {
        if (! $this->canSync) {
            Flux::toast(variant: 'danger', text: __('Bind a game account and set the alliance ID in team settings first.'));

            return;
        }

        $running = $this->team->imports()
            ->where('type', $type)
            ->whereIn('status', [ImportStatus::Pending, ImportStatus::Processing])
            ->exists();

        if ($running) {
            Flux::toast(variant: 'warning', text: __('That sync is already running.'));

            return;
        }

        $startSync->handle($this->team, Auth::user(), $type);

        unset($this->latestSyncs);

        Flux::toast(variant: 'success', text: __('Sync queued. This page updates when it finishes.'));
    }

    /**
     * Load the selected lineup, seeding the suggestion first if it has none yet.
     */
    private function openLineup(): void
    {
        $this->clearComputed();

        $match = $this->match;

        if ($match !== null && $match->hasRegistrants() && $match->slots->isEmpty()) {
            app(ResetDesertStormLineup::class)->handle($match);
            $this->clearComputed();
            $match = $this->match;
        }

        $slots = $match?->slots ?? collect();

        $this->names = $slots->mapWithKeys(fn ($slot): array => [$slot->position => $slot->name])->all();
        $this->players = $slots->mapWithKeys(fn ($slot): array => [$slot->position => $slot->desert_storm_registrant_id])->all();
    }

    /**
     * @return list<int>
     */
    private function placedIds(): array
    {
        return collect($this->players)->filter()->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * Registrations in either squad on the given Fridays.
     *
     * @param  list<string>  $dates
     * @return EloquentCollection<int, DesertStormRegistrant>
     */
    private function registrantsOn(array $dates): EloquentCollection
    {
        if ($dates === []) {
            return new EloquentCollection;
        }

        return DesertStormRegistrant::query()
            ->with('match')
            ->whereHas('match', fn ($query) => $query
                ->where('team_id', $this->team->id)
                ->where(function ($query) use ($dates): void {
                    foreach ($dates as $date) {
                        $query->orWhereDate('match_on', $date);
                    }
                }))
            ->get();
    }

    private function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }

    private function clearComputed(): void
    {
        unset(
            $this->squadEnum,
            $this->matchDate,
            $this->matchDates,
            $this->match,
            $this->previousDate,
            $this->previous,
            $this->lastWeek,
            $this->missCounts,
            $this->starters,
            $this->subs,
            $this->unplaced,
            $this->notSignedUp,
            $this->previousBench,
            $this->latestSyncs,
            $this->lineupText,
        );
    }
}; ?>

@php
    $syncRunning = $this->latestSyncs->contains(fn ($import) => in_array($import->status, [\App\Enums\ImportStatus::Pending, \App\Enums\ImportStatus::Processing], true));
@endphp

<section class="w-full" @if ($syncRunning) wire:poll.5s="refreshData" @endif>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl">{{ __('Desert Storm') }}</flux:heading>
            <flux:subheading>{{ __('Plan each squad\'s starter assignments from last week\'s lineup.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button
                size="sm"
                icon="arrow-path"
                wire:click="syncResults"
                wire:confirm="{{ __('Read last Friday\'s results from the game? Logging in kicks the game account off any other device.') }}"
                :disabled="! $this->canSync"
                data-test="ds-sync-results"
            >
                {{ __('Sync results') }}
            </flux:button>

            <flux:button
                size="sm"
                icon="arrow-path"
                wire:click="syncRegistrants"
                wire:confirm="{{ __('Read this week\'s registrants from the game? Logging in kicks the game account off any other device.') }}"
                :disabled="! $this->canSync"
                data-test="ds-sync-registrants"
            >
                {{ __('Sync registrants') }}
            </flux:button>
        </div>
    </div>

    @if (! $this->canSync)
        <flux:callout variant="secondary" icon="information-circle" class="mt-4" data-test="ds-cannot-sync">
            <flux:callout.text>{{ __('Syncing needs a bound game account and an alliance ID in team settings.') }}</flux:callout.text>
        </flux:callout>
    @endif

    @foreach ($this->latestSyncs as $type => $import)
        @if ($import->status === \App\Enums\ImportStatus::Failed)
            <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4" wire:key="sync-failed-{{ $type }}" data-test="ds-sync-failed-{{ $type }}">
                <flux:callout.heading>{{ __('The last :type sync failed', ['type' => strtolower($import->type->label())]) }}</flux:callout.heading>
                <flux:callout.text>{{ $import->error }}</flux:callout.text>
            </flux:callout>
        @elseif (in_array($import->status, [\App\Enums\ImportStatus::Pending, \App\Enums\ImportStatus::Processing], true))
            <flux:callout variant="secondary" icon="arrow-path" class="mt-4" wire:key="sync-running-{{ $type }}" data-test="ds-sync-running-{{ $type }}">
                <flux:callout.text>{{ __(':type sync is running…', ['type' => $import->type->label()]) }}</flux:callout.text>
            </flux:callout>
        @endif
    @endforeach

    <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <flux:radio.group variant="segmented" wire:model.live="squad" data-test="ds-squad">
            @foreach (\App\Enums\DesertStormSquad::cases() as $option)
                <flux:radio :value="$option->value" :label="$option->label()" />
            @endforeach
        </flux:radio.group>

        <div class="w-full sm:w-64">
            <flux:select wire:model.live="matchOn" data-test="ds-match-picker">
                @foreach ($this->matchDates as $date)
                    <flux:select.option :value="$date->toDateString()">
                        {{ $date->format('D M j, Y') }}{{ $date->isSameDay($this->upcomingDate) ? ' · '.__('upcoming') : '' }}
                    </flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        {{-- Last week's lineup and how everyone did --}}
        <div data-test="ds-previous">
            <div class="flex items-baseline justify-between gap-2">
                <flux:heading size="lg">{{ __('Last week') }}</flux:heading>

                @if ($this->previous)
                    <flux:text class="text-zinc-500 dark:text-zinc-400">
                        {{ $this->previous->match_on->format('D M j') }}
                        · {{ $this->previous->hasResults() ? __('results read :when', ['when' => $this->previous->participants_synced_at->diffForHumans()]) : __('no results yet') }}
                    </flux:text>
                @endif
            </div>

            @if (! $this->previous)
                <div class="mt-3 rounded-lg border border-dashed border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="ds-previous-empty">
                    <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No earlier match on record for :squad.', ['squad' => $this->squadEnum->label()]) }}</flux:text>
                </div>
            @else
                <div class="mt-3 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                    @foreach ($this->previous->slots as $slot)
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm" wire:key="prev-slot-{{ $slot->id }}" data-test="ds-previous-slot">
                            <span class="min-w-0 flex-1 truncate text-zinc-500 dark:text-zinc-400">{{ $slot->name }}</span>
                            <span class="font-medium">{{ $slot->registrant?->name ?? '—' }}</span>

                            @if ($slot->registrant)
                                @foreach ($this->resultBadges($slot->registrant) as $badge)
                                    <flux:badge size="sm" :color="$badge['color']">{{ $badge['label'] }}</flux:badge>
                                @endforeach
                            @endif
                        </div>
                    @endforeach
                </div>

                @if ($this->previousBench->isNotEmpty())
                    <flux:heading size="sm" class="mt-4">{{ __('Subs and others') }}</flux:heading>

                    <div class="mt-2 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                        @foreach ($this->previousBench as $registrant)
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm" wire:key="prev-bench-{{ $registrant->id }}" data-test="ds-previous-bench">
                                <span class="min-w-0 flex-1 truncate font-medium">{{ $registrant->name }}</span>
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ $registrant->role?->label() ?? __('Unplaced') }}</flux:text>

                                @foreach ($this->resultBadges($registrant) as $badge)
                                    <flux:badge size="sm" :color="$badge['color']">{{ $badge['label'] }}</flux:badge>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </div>

        {{-- This week's plan --}}
        <div data-test="ds-plan">
            <div class="flex items-baseline justify-between gap-2">
                <flux:heading size="lg">{{ __('This week') }}</flux:heading>

                <flux:text class="text-zinc-500 dark:text-zinc-400">
                    {{ $this->matchDate->format('D M j') }}
                    @if ($this->match?->hasRegistrants())
                        · {{ __('registrants read :when', ['when' => $this->match->registrants_synced_at->diffForHumans()]) }}
                    @endif
                </flux:text>
            </div>

            @if (! $this->match?->hasRegistrants())
                <div class="mt-3 rounded-lg border border-dashed border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="ds-plan-empty">
                    <flux:text class="text-zinc-500 dark:text-zinc-400">
                        {{ __('Registrants are read from the game on Thursday at 06:00 server time. The suggested lineup appears here once they are in.') }}
                    </flux:text>
                </div>
            @else
                <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="sparkles"
                        wire:click="resetToSuggestion"
                        wire:confirm="{{ __('Replace every player pick with the suggested lineup? Slot names are kept.') }}"
                        data-test="ds-reset"
                    >
                        {{ __('Reset to suggestion') }}
                    </flux:button>

                    <div x-data="{ copied: false }">
                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="clipboard-document"
                            x-on:click="navigator.clipboard.writeText($refs.lineup.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                            data-test="ds-copy"
                        >
                            <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy lineup') }}'">{{ __('Copy lineup') }}</span>
                        </flux:button>
                        <textarea x-ref="lineup" class="hidden" readonly data-test="ds-lineup-text">{{ $this->lineupText }}</textarea>
                    </div>
                </div>

                @if (collect($players)->filter()->isNotEmpty())
                    @php
                        $imageUrl = route('desert-storm.lineup-image', ['desertStormMatch' => $this->match, 'v' => md5($this->lineupText)]);
                        $downloadUrl = route('desert-storm.lineup-image', ['desertStormMatch' => $this->match, 'download' => 1]);
                    @endphp

                    <div class="mt-3 flex items-start gap-4 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="ds-image">
                        <a href="{{ $imageUrl }}" target="_blank" class="shrink-0">
                            <img src="{{ $imageUrl }}" alt="{{ __(':squad lineup image', ['squad' => $this->squadEnum->label()]) }}" class="h-40 w-auto rounded-md" loading="lazy">
                        </a>

                        <div class="flex flex-col gap-2">
                            <flux:text class="text-zinc-500 dark:text-zinc-400">
                                {{ __('A poster of this lineup to share in chat. It updates as you change the lineup.') }}
                            </flux:text>

                            <div>
                                <flux:button size="sm" icon="arrow-down-tray" :href="$downloadUrl" data-test="ds-download-image">
                                    {{ __('Download image') }}
                                </flux:button>
                            </div>
                        </div>
                    </div>
                @endif

                @php
                    $starters = $this->starters->keyBy('id');
                    $placed = collect($players)->filter()->map(fn ($id) => (int) $id);
                @endphp

                <div class="mt-3 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                    @foreach ($names as $position => $name)
                        @php
                            $chosen = $starters->get((int) ($players[$position] ?? 0));
                            $slotRegistrant = $this->match->registrants->firstWhere('id', (int) ($players[$position] ?? 0));
                        @endphp

                        <div class="flex flex-col gap-2 px-4 py-3" wire:key="slot-{{ $position }}" data-test="ds-slot">
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                <div class="sm:w-2/5">
                                    <flux:input size="sm" wire:model.blur="names.{{ $position }}" :aria-label="__('Slot :position name', ['position' => $position])" data-test="ds-slot-name-{{ $position }}" />
                                </div>

                                <div class="flex-1">
                                    <flux:select
                                        size="sm"
                                        variant="combobox"
                                        wire:model.live="players.{{ $position }}"
                                        :placeholder="__('Leave open')"
                                        :empty="__('No starters match that name.')"
                                        clearable
                                        data-test="ds-slot-player-{{ $position }}"
                                    >
                                        @foreach ($this->starters as $starter)
                                            <flux:select.option
                                                :value="$starter->id"
                                                selected-label="{{ $starter->name }}"
                                                :disabled="$placed->contains($starter->id) && (int) ($players[$position] ?? 0) !== $starter->id"
                                                wire:key="slot-{{ $position }}-option-{{ $starter->id }}"
                                            >
                                                {{ $starter->name }} · {{ $this->power($starter->hero_power) }}
                                            </flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                            </div>

                            @if ($chosen)
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($this->planBadges($chosen) as $badge)
                                        <flux:badge size="sm" :color="$badge['color']">{{ $badge['label'] }}</flux:badge>
                                    @endforeach
                                </div>
                            @elseif ($slotRegistrant)
                                <div>
                                    <flux:badge size="sm" color="amber" icon="exclamation-triangle" data-test="ds-slot-not-starter">
                                        {{ __(':name is no longer a starter', ['name' => $slotRegistrant->name]) }}
                                    </flux:badge>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>

                @if ($this->unplaced->isNotEmpty())
                    <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4" data-test="ds-unplaced">
                        <flux:callout.heading>{{ __('Starters not yet placed') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ $this->unplaced->map(fn ($starter) => $starter->name.' ('.$this->power($starter->hero_power).')')->implode(', ') }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <flux:heading size="sm" class="mt-4">{{ __('Subs') }}</flux:heading>

                <div class="mt-2 divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                    @forelse ($this->subs as $sub)
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm" wire:key="sub-{{ $sub->id }}" data-test="ds-sub">
                            <span class="min-w-0 flex-1 truncate font-medium">{{ $sub->name }}</span>
                            <span class="text-zinc-500 tabular-nums dark:text-zinc-400">{{ $this->power($sub->hero_power) }}</span>

                            @foreach ($this->planBadges($sub) as $badge)
                                <flux:badge size="sm" :color="$badge['color']">{{ $badge['label'] }}</flux:badge>
                            @endforeach
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm">
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No subs registered.') }}</flux:text>
                        </div>
                    @endforelse
                </div>
            @endif
        </div>
    </div>

    @if ($this->notSignedUp->isNotEmpty())
        <div class="mt-8" data-test="ds-not-signed-up">
            <flux:heading size="lg">{{ __('Last week\'s players who didn\'t sign up') }}</flux:heading>

            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($this->notSignedUp as $registrant)
                    <flux:badge :color="$registrant->missed() ? 'red' : 'zinc'" wire:key="not-signed-{{ $registrant->id }}">
                        {{ $registrant->name }} · {{ $registrant->role?->label() }}{{ $registrant->missed() ? ' · '.__('missed') : '' }}
                    </flux:badge>
                @endforeach
            </div>
        </div>
    @endif
</section>
