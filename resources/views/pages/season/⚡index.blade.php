<?php

use App\Actions\Season\RefreshSeasonSnapshot;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\LastWar\Season\SeasonAlliance;
use App\LastWar\Season\SeasonCsv;
use App\LastWar\Season\SeasonTiers;
use App\Models\Import;
use App\Models\Season;
use App\Models\SeasonSnapshot;
use App\Models\Team;
use Carbon\CarbonInterval;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Title('Spice')] class extends Component
{
    /**
     * The refresh this page started or found running, watched until it finishes.
     */
    public ?int $watchingImportId = null;

    public ?string $selectedAllianceId = null;

    public function mount(): void
    {
        $this->watchingImportId = $this->runningImport?->id;
    }

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function season(): ?Season
    {
        return $this->team->currentSeason();
    }

    #[Computed]
    public function snapshot(): ?SeasonSnapshot
    {
        return $this->season?->snapshots()->with('season')->latest('taken_at')->first();
    }

    #[Computed]
    public function runningImport(): ?Import
    {
        return RefreshSeasonSnapshot::running($this->team);
    }

    /**
     * The latest refresh, when it ended without new standings: it failed, found no season
     * running, or found the game has moved on to a season that is not set up yet.
     */
    #[Computed]
    public function unsuccessfulImport(): ?Import
    {
        $import = $this->team->imports()->where('type', ImportType::SeasonSnapshot)->latest('id')->first();

        if ($import === null || $import->id === $this->snapshot?->import_id) {
            return null;
        }

        return match (true) {
            $import->status === ImportStatus::Failed => $import,
            $import->status === ImportStatus::Completed && ($import->results['off_season'] ?? $import->results['new_season'] ?? false) => $import,
            default => null,
        };
    }

    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('manageSeason', $this->team);
    }

    #[Computed]
    public function hasGameAccount(): bool
    {
        return $this->team->gameAccount()->exists();
    }

    /**
     * How long a refresh takes, from the last few that finished, or from the number of
     * reads and the pause between them when none has.
     */
    #[Computed]
    public function estimatedSeconds(): int
    {
        $durations = $this->team->imports()
            ->where('type', ImportType::SeasonSnapshot)
            ->where('status', ImportStatus::Completed)
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Import $import): int => (int) $import->created_at->diffInSeconds($import->completed_at, true))
            ->sort()
            ->values();

        if ($durations->isNotEmpty()) {
            return (int) max(15, $durations->median());
        }

        $reads = 2 + 2 * count(config('season.rankings'));

        return (int) (15 + $reads * config('season.pause_seconds'));
    }

    #[Computed]
    public function estimate(): string
    {
        $seconds = (int) (ceil($this->estimatedSeconds / 15) * 15);

        return CarbonInterval::seconds($seconds)->cascade()->forHumans();
    }

    /**
     * Each faction's alliances grouped into matchup tiers.
     *
     * @return Collection<int, array{faction: int, name: string, ours: bool, tiers: list<array{label: string, alliances: Collection<int, SeasonAlliance>}>}>
     */
    #[Computed]
    public function factions(): Collection
    {
        $snapshot = $this->snapshot;

        if ($snapshot === null) {
            return collect();
        }

        $standings = $snapshot->standings();

        return collect(array_keys($snapshot->factions))
            ->map(fn ($faction): int => (int) $faction)
            ->map(fn (int $faction): array => [
                'faction' => $faction,
                'name' => $snapshot->factionName($faction),
                'ours' => $faction === $snapshot->our_faction,
                'tiers' => array_map(fn (array $tier, int $index): array => [
                    'label' => $tier['label'],
                    'alliances' => $standings->filter(fn (SeasonAlliance $alliance): bool => $alliance->faction === $faction
                        && SeasonTiers::indexFor($alliance->matchupRank) === $index)->values(),
                ], SeasonTiers::all(), array_keys(SeasonTiers::all())),
            ]);
    }

    #[Computed]
    public function ourAlliance(): ?SeasonAlliance
    {
        return $this->snapshot?->standings()->first(fn (SeasonAlliance $alliance): bool => $alliance->allianceId === $this->team->allianceId());
    }

    /**
     * The tier opened by default on both factions: the one our alliance is in.
     */
    #[Computed]
    public function openTier(): int
    {
        return $this->ourAlliance === null ? 0 : SeasonTiers::indexFor($this->ourAlliance->matchupRank);
    }

    #[Computed]
    public function selectedAlliance(): ?SeasonAlliance
    {
        return $this->snapshot?->standings()->first(fn (SeasonAlliance $alliance): bool => $alliance->allianceId === $this->selectedAllianceId);
    }

    public function refresh(RefreshSeasonSnapshot $refresh): void
    {
        try {
            $this->watchingImportId = $refresh->handle($this->team, Auth::user())->id;
        } catch (ValidationException $e) {
            $this->addError('refresh', $e->validator->errors()->first());

            return;
        }

        unset($this->runningImport, $this->unsuccessfulImport);
    }

    /**
     * Check on the watched refresh, and announce it once it finishes.
     */
    public function checkRefresh(): void
    {
        if ($this->watchingImportId === null || $this->runningImport !== null) {
            return;
        }

        $import = Import::find($this->watchingImportId);
        $this->watchingImportId = null;

        match (true) {
            $import?->status === ImportStatus::Failed => Flux::toast(variant: 'danger', text: __('The refresh failed.')),
            (bool) ($import?->results['new_season'] ?? false) => Flux::toast(variant: 'warning', text: __('The game has moved on to a new season. Set it up to keep refreshing.')),
            (bool) ($import?->results['off_season'] ?? false) => Flux::toast(variant: 'warning', text: __('No season is running right now.')),
            default => Flux::toast(variant: 'success', text: __('Spice standings refreshed.')),
        };
    }

    public function showLosses(string $allianceId): void
    {
        $this->selectedAllianceId = $allianceId;

        Flux::modal('spice-losses')->show();
    }

    public function download(SeasonCsv $csv): ?StreamedResponse
    {
        $snapshot = $this->snapshot;

        if ($snapshot === null) {
            return null;
        }

        return response()->streamDownload(
            fn () => $csv->write($snapshot, fopen('php://output', 'w')),
            'spice-'.$snapshot->taken_at->format('Ymd-Hi').'.csv',
            ['Content-Type' => 'text/csv'],
        );
    }
}; ?>

<section class="w-full">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Spice') }}</flux:heading>
            <flux:subheading>
                @if ($this->snapshot)
                    {{ $this->season->name }}
                    · {{ __('Round :round', ['round' => $this->snapshot->round ?? '—']) }}
                    · <span title="{{ $this->snapshot->taken_at->toDayDateTimeString() }} UTC">{{ __('read :ago', ['ago' => $this->snapshot->taken_at->diffForHumans()]) }}</span>
                    @if ($this->snapshot->ended)
                        · {{ __('season ended') }}
                    @endif
                @else
                    {{ __('Every alliance’s spice in the season, read straight from the game.') }}
                @endif
            </flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($this->snapshot)
                <flux:button icon="arrow-down-tray" wire:click="download" data-test="spice-download">
                    {{ __('Download CSV') }}
                </flux:button>
            @endif

            @if ($this->canManage && $this->season)
                <flux:button icon="cog-6-tooth" :href="route('season.setup', ['season' => $this->season->id])" wire:navigate data-test="spice-setup-edit">
                    {{ __('Season setup') }}
                </flux:button>
            @endif

            @if ($this->canManage)
                <flux:button
                    variant="primary"
                    icon="arrow-path"
                    wire:click="refresh"
                    :disabled="$this->runningImport !== null || ! $this->hasGameAccount || ! $this->season"
                    data-test="spice-refresh"
                >
                    {{ $this->runningImport ? __('Refreshing…') : __('Refresh from game') }}
                </flux:button>
            @endif
        </div>
    </div>

    <flux:error name="refresh" class="mt-2" />

    <flux:callout icon="information-circle" class="mt-6" data-test="spice-notes">
        <flux:callout.heading>{{ __('Before you refresh') }}</flux:callout.heading>
        <flux:callout.text>
            <ul class="list-disc space-y-1 ps-4">
                <li>{{ __('A refresh takes about :time once the queue picks it up.', ['time' => $this->estimate]) }}</li>
                <li>{{ __('It signs in to the game as this team’s bound account, which logs out anyone playing on that account.') }}</li>
                <li>{{ __('Spice only exists while a season is running. Between seasons the game has nothing to read, so a refresh reports that no season is active.') }}</li>
                <li>{{ __('Spice per hour is measured from each alliance’s spice between refreshes, less battle loot, so it shows from the second refresh of a season on.') }}</li>
            </ul>
        </flux:callout.text>
    </flux:callout>

    @if ($this->season === null)
        <flux:callout variant="warning" icon="sparkles" class="mt-4" data-test="spice-needs-setup">
            <flux:callout.heading>{{ __('Set up the season first') }}</flux:callout.heading>
            <flux:callout.text>
                {{ $this->canManage
                    ? __('Tell the site what this season’s factions are called and how much spice each building costs, then refresh from the game.')
                    : __('An admin or the owner needs to set up the season before standings can be read.') }}
            </flux:callout.text>
            @if ($this->canManage)
                <x-slot name="actions">
                    <flux:button variant="primary" :href="route('season.setup')" wire:navigate>{{ __('Set up season') }}</flux:button>
                </x-slot>
            @endif
        </flux:callout>
    @endif

    @if (! $this->hasGameAccount)
        <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4">
            <flux:callout.text>{{ __('This team has no bound game account, so it cannot refresh from the game.') }}</flux:callout.text>
        </flux:callout>
    @endif

    @if ($this->runningImport)
        <div
            wire:poll.3s="checkRefresh"
            class="mt-4 flex items-center gap-3 rounded-lg border border-dashed border-zinc-200 p-4 dark:border-zinc-700"
            data-test="spice-refreshing"
        >
            <flux:icon.loading class="size-5" />
            <flux:text>
                {{ __('Reading the season from the game. Started :ago; this page updates when it finishes.', ['ago' => $this->runningImport->created_at->diffForHumans()]) }}
            </flux:text>
        </div>
    @elseif ($this->unsuccessfulImport?->status === ImportStatus::Failed)
        <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="spice-failed">
            <flux:callout.heading>{{ __('The last refresh failed') }}</flux:callout.heading>
            <flux:callout.text>{{ $this->unsuccessfulImport->error }}</flux:callout.text>
        </flux:callout>
    @elseif ($this->unsuccessfulImport?->results['new_season'] ?? false)
        <flux:callout variant="warning" icon="sparkles" class="mt-4" data-test="spice-new-season">
            <flux:callout.heading>{{ __('A new season has started') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('The game reports Season :id, but :season is set up. Set up the new season to keep refreshing; the standings below are from :season.', [
                    'id' => $this->unsuccessfulImport->results['game_season_id'] ?? '?',
                    'season' => $this->season?->name,
                ]) }}
            </flux:callout.text>
            @if ($this->canManage)
                <x-slot name="actions">
                    <flux:button variant="primary" :href="route('season.setup')" wire:navigate>{{ __('Set up new season') }}</flux:button>
                </x-slot>
            @endif
        </flux:callout>
    @elseif ($this->unsuccessfulImport)
        <flux:callout variant="warning" icon="moon" class="mt-4" data-test="spice-off-season">
            <flux:callout.heading>{{ __('No season is running') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('The refresh :ago found no season data. The standings below are from the last season read.', ['ago' => $this->unsuccessfulImport->created_at->diffForHumans()]) }}
            </flux:callout.text>
        </flux:callout>
    @endif

    @if ($this->snapshot && $this->snapshot->failed_reads !== [])
        <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4">
            <flux:callout.text>
                {{ __('Some reads failed on the last refresh, so parts of this may be missing: :reads', ['reads' => implode(', ', $this->snapshot->failed_reads)]) }}
            </flux:callout.text>
        </flux:callout>
    @endif

    @if ($this->snapshot === null && $this->season)
        <div class="mt-6 rounded-lg border border-dashed border-zinc-200 p-12 text-center dark:border-zinc-700" data-test="spice-empty">
            <flux:text>{{ __('No standings yet. Refresh from the game to read the current season.') }}</flux:text>
        </div>
    @elseif ($this->snapshot)
        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            @foreach ($this->factions as $faction)
                <div wire:key="faction-{{ $faction['faction'] }}" data-test="spice-faction-{{ $faction['faction'] }}">
                    <div class="mb-3 flex items-center gap-2">
                        <flux:heading size="lg" level="2">{{ $faction['name'] }}</flux:heading>
                        @if ($faction['ours'])
                            <flux:badge color="green" size="sm" icon="flag" data-test="spice-our-faction">{{ __('Our faction') }}</flux:badge>
                        @endif
                    </div>

                    <flux:accordion>
                        @foreach ($faction['tiers'] as $index => $tier)
                            @continue($tier['alliances']->isEmpty())

                            <flux:accordion.item
                                transition
                                :expanded="$index === $this->openTier"
                                wire:key="tier-{{ $faction['faction'] }}-{{ $index }}"
                                data-test="spice-tier-{{ $faction['faction'] }}-{{ $index }}"
                            >
                                <flux:accordion.heading>
                                    {{ __('Ranks :tier', ['tier' => $tier['label']]) }}
                                    <span class="ms-1 text-zinc-500 dark:text-zinc-400">({{ $tier['alliances']->count() }})</span>
                                </flux:accordion.heading>

                                <flux:accordion.content>
                                    <flux:table>
                                        <flux:table.columns>
                                            <flux:table.column class="w-10"><span title="{{ __('Rank in faction, and overall across both factions below it') }}">#</span></flux:table.column>
                                            <flux:table.column>{{ __('Alliance') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Spice') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Per hour') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Full wipe') }}</flux:table.column>
                                        </flux:table.columns>

                                        <flux:table.rows>
                                            @foreach ($tier['alliances'] as $alliance)
                                                @php($ours = $alliance->allianceId === $this->team->allianceId())
                                                <flux:table.row
                                                    :key="$alliance->allianceId"
                                                    :class="$ours ? 'bg-green-50 dark:bg-green-950/40' : ''"
                                                    data-test="spice-row-{{ $alliance->abbr }}"
                                                >
                                                    <flux:table.cell class="tabular-nums">
                                                        <div class="font-medium text-zinc-800 dark:text-white">{{ $alliance->matchupRank }}</div>
                                                        @if ($alliance->overallRank)
                                                            <div class="text-xs text-zinc-500 dark:text-zinc-400" title="{{ __('Overall, by spice across both factions') }}" data-test="spice-overall-{{ $alliance->abbr }}">{{ $alliance->overallRank }}</div>
                                                        @endif
                                                    </flux:table.cell>
                                                    <flux:table.cell>
                                                        <div class="font-medium text-zinc-800 dark:text-white">{{ $alliance->abbr }}</div>
                                                        <div class="max-w-40 truncate text-xs text-zinc-500 dark:text-zinc-400" title="{{ $alliance->name }}">
                                                            {{ $alliance->name }}@if ($alliance->warzone) · #{{ $alliance->warzone }}@endif
                                                        </div>
                                                    </flux:table.cell>
                                                    <flux:table.cell align="end" class="tabular-nums">{{ $alliance->spice === null ? '—' : Number::format($alliance->spice) }}</flux:table.cell>
                                                    <flux:table.cell align="end" class="tabular-nums">
                                                        @if ($alliance->productionRate === null)
                                                            <span class="text-zinc-400" title="{{ __('Measured from the second refresh of the season on') }}">—</span>
                                                        @elseif ($alliance->productionMeasured)
                                                            <span title="{{ __('Spice gained per hour since the previous refresh, less battle loot') }}">{{ Number::format($alliance->productionRate) }}</span>
                                                        @else
                                                            <span class="text-zinc-500 dark:text-zinc-400" title="{{ __('Not measurable this refresh; last measured rate') }}">{{ Number::format($alliance->productionRate) }}*</span>
                                                        @endif
                                                    </flux:table.cell>
                                                    <flux:table.cell align="end">
                                                        <flux:button
                                                            size="sm"
                                                            variant="ghost"
                                                            class="tabular-nums"
                                                            wire:click="showLosses('{{ $alliance->allianceId }}')"
                                                            data-test="spice-loss-{{ $alliance->abbr }}"
                                                        >
                                                            {{ $alliance->ancillaries === null ? '~' : '' }}{{ Number::format($alliance->fullWipeLoss()) }}
                                                        </flux:button>
                                                    </flux:table.cell>
                                                </flux:table.row>
                                            @endforeach
                                        </flux:table.rows>
                                    </flux:table>
                                </flux:accordion.content>
                            </flux:accordion.item>
                        @endforeach
                    </flux:accordion>
                </div>
            @endforeach
        </div>
    @endif

    <flux:modal name="spice-losses" class="w-full max-w-lg">
        @if ($alliance = $this->selectedAlliance)
            <div class="space-y-4" data-test="spice-loss-breakdown">
                <div>
                    <flux:heading size="lg">{{ __(':abbr spice at risk', ['abbr' => $alliance->abbr]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('From :spice spice. The main building costs :main and each ancillary :ancillary. Destroying the main building wins the battle.', [
                            'spice' => Number::format($alliance->spice ?? 0),
                            'main' => Number::percentage($alliance->rules->main * 100, maxPrecision: 2),
                            'ancillary' => Number::percentage($alliance->rules->ancillary * 100, maxPrecision: 2),
                        ]) }}
                    </flux:text>
                    @if ($alliance->ancillaries === null)
                        <flux:text class="mt-1 text-amber-600 dark:text-amber-400">
                            {{ __('The game did not say how many ancillary buildings they have, so this assumes all :count.', ['count' => $alliance->plannedAncillaries()]) }}
                        </flux:text>
                    @endif
                </div>

                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Ancillaries destroyed') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Main held') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Main destroyed') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @php($breakdown = collect($alliance->lossBreakdown())->groupBy('ancillaries'))
                        @foreach ($breakdown as $ancillaries => $combos)
                            <flux:table.row :key="'losses-'.$ancillaries">
                                <flux:table.cell>{{ $ancillaries }} / {{ $alliance->plannedAncillaries() }}</flux:table.cell>
                                @foreach ($combos->sortBy('main') as $combo)
                                    <flux:table.cell align="end" class="tabular-nums">
                                        <div @class(['font-semibold' => $combo['main'] && $ancillaries === $alliance->plannedAncillaries()])>{{ Number::format($combo['loss']) }}</div>
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ Number::percentage($combo['share'] * 100, maxPrecision: 2) }}</div>
                                    </flux:table.cell>
                                @endforeach
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endif
    </flux:modal>
</section>
