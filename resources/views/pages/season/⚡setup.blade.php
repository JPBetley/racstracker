<?php

use App\Actions\Season\SaveSeasonSetup;
use App\LastWar\Season\GameSeasonDetector;
use App\LastWar\Season\SeasonRules;
use App\Models\Season;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Season Setup')] class extends Component
{
    /**
     * The season being edited; empty when setting up a new one.
     */
    #[Url(as: 'season')]
    #[Locked]
    public ?int $seasonId = null;

    public int $step = 1;

    #[Locked]
    public ?int $detectedSeason = null;

    public string $name = '';

    public string $gameSeasonId = '';

    /** @var array<int, string> */
    public array $factionNames = [];

    public string $lossMain = '';

    public string $lossAncillary = '';

    public string $maxAncillaries = '';

    public function mount(GameSeasonDetector $detector): void
    {
        Gate::authorize('manageSeason', $this->team);

        $season = $this->seasonId === null ? null : ($this->team->seasons()->find($this->seasonId) ?? abort(404));
        $template = $season ?? $this->team->currentSeason();
        $rules = $template?->rules() ?? SeasonRules::defaults();

        $this->detectedSeason = $this->team->gameAccount === null ? null : $detector->forTeam($this->team);

        $gameSeason = $season?->game_season_id ?? ($this->detectedSeason ?: null);
        $this->gameSeasonId = (string) ($gameSeason ?? '');
        $this->name = $season?->name ?? ($gameSeason ? __('Season :id', ['id' => $gameSeason]) : '');
        $this->factionNames = collect(array_keys(config('season.rankings')))
            ->mapWithKeys(fn (int $id): array => [$id => $template?->factions()[$id] ?? config("season.factions.{$id}") ?? __('Faction :id', ['id' => $id])])
            ->all();
        $this->lossMain = self::percent($rules->main);
        $this->lossAncillary = self::percent($rules->ancillary);
        $this->maxAncillaries = (string) $rules->maxAncillaries;
    }

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function editing(): ?Season
    {
        return $this->seasonId === null ? null : $this->team->seasons()->find($this->seasonId);
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function steps(): array
    {
        return [1 => __('Season'), 2 => __('Factions'), 3 => __('Spice at risk'), 4 => __('Review')];
    }

    public function next(): void
    {
        $this->validate($this->rulesFor($this->step), [], $this->attributeNames());

        $this->step = min(count($this->steps), $this->step + 1);
    }

    public function back(): void
    {
        $this->step = max(1, $this->step - 1);
    }

    public function goTo(int $step): void
    {
        if ($step < $this->step) {
            $this->step = $step;
        }
    }

    public function save(SaveSeasonSetup $save): void
    {
        try {
            $save->handle($this->team, Auth::user(), [
                'name' => $this->name,
                'game_season_id' => $this->gameSeasonId,
                'faction_names' => $this->factionNames,
                'loss_main' => $this->lossMain,
                'loss_ancillary' => $this->lossAncillary,
                'max_ancillaries' => $this->maxAncillaries,
            ], $this->editing);
        } catch (ValidationException $e) {
            $first = (string) array_key_first($e->errors());

            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn (array $messages, string $key): array => [self::field($key) => $messages])->all());
            $this->step = match (true) {
                str_starts_with($first, 'faction_names') => 2,
                str_starts_with($first, 'loss'), $first === 'max_ancillaries' => 3,
                default => 1,
            };

            return;
        }

        Flux::toast(variant: 'success', text: $this->editing ? __('Season updated.') : __('Season set up. You can refresh from the game now.'));

        $this->redirectRoute('season.index', ['current_team' => $this->team->slug], navigate: true);
    }

    /**
     * @return array<string, list<string>>
     */
    private function rulesFor(int $step): array
    {
        return match ($step) {
            1 => ['name' => ['required', 'string', 'max:60'], 'gameSeasonId' => ['nullable', 'integer', 'min:1', 'max:999']],
            2 => collect(array_keys($this->factionNames))->mapWithKeys(fn (int $id): array => ["factionNames.{$id}" => ['required', 'string', 'max:40']])->all(),
            3 => [
                'lossMain' => ['required', 'numeric', 'min:0', 'max:100'],
                'lossAncillary' => ['required', 'numeric', 'min:0', 'max:100'],
                'maxAncillaries' => ['required', 'integer', 'min:0', 'max:10'],
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string>
     */
    private function attributeNames(): array
    {
        return [
            'gameSeasonId' => __('game season'),
            'lossMain' => __('main building loss'),
            'lossAncillary' => __('ancillary loss'),
            'maxAncillaries' => __('ancillary buildings'),
            ...collect(array_keys($this->factionNames))->mapWithKeys(fn (int $id): array => ["factionNames.{$id}" => __('faction :id name', ['id' => $id])])->all(),
        ];
    }

    /**
     * The component property an action's validation key belongs to.
     */
    private static function field(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'faction_names.') => 'factionNames.'.substr($key, strlen('faction_names.')),
            default => Str::camel($key),
        };
    }

    private static function percent(float $share): string
    {
        return rtrim(rtrim(number_format($share * 100, 2, '.', ''), '0'), '.');
    }
}; ?>

<section class="mx-auto w-full max-w-2xl">
    <flux:heading size="xl" level="1">{{ $this->editing ? __('Edit :season', ['season' => $this->editing->name]) : __('Season Setup') }}</flux:heading>
    <flux:subheading>{{ __('What the game does not tell us: what the factions are called and how much spice each building costs.') }}</flux:subheading>

    <nav class="mt-6 flex flex-wrap gap-2" aria-label="{{ __('Setup steps') }}" data-test="setup-steps">
        @foreach ($this->steps as $number => $label)
            <flux:badge
                as="button"
                type="button"
                wire:key="step-{{ $number }}"
                wire:click="goTo({{ $number }})"
                :color="$number === $step ? 'blue' : ($number < $step ? 'green' : 'zinc')"
                :icon="$number < $step ? 'check' : null"
            >
                {{ $number }}. {{ $label }}
            </flux:badge>
        @endforeach
    </nav>

    <form wire:submit="{{ $step === count($this->steps) ? 'save' : 'next' }}" class="mt-6 space-y-6">
        @if ($step === 1)
            <div class="space-y-6" data-test="setup-step-season">
                @if ($detectedSeason)
                    <flux:callout icon="signal" color="blue">
                        <flux:callout.text>{{ __('The game reports Season :id is running.', ['id' => $detectedSeason]) }}</flux:callout.text>
                    </flux:callout>
                @elseif ($detectedSeason === 0)
                    <flux:callout icon="moon" variant="warning">
                        <flux:callout.text>{{ __('The game reports no season running right now. You can still set one up ahead of time.') }}</flux:callout.text>
                    </flux:callout>
                @else
                    <flux:callout icon="information-circle">
                        <flux:callout.text>{{ __('The game could not be asked which season is running. Leave the game season empty and the first refresh fills it in.') }}</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:input wire:model="name" :label="__('Name')" :placeholder="__('Season 3')" required />

                <flux:input
                    wire:model="gameSeasonId"
                    type="number"
                    min="1"
                    :label="__('Game season')"
                    :description="__('The season number the game uses. A refresh that sees a different number stops and asks for the new season to be set up.')"
                />
            </div>
        @elseif ($step === 2)
            <div class="space-y-6" data-test="setup-step-factions">
                <flux:text>{{ __('The game only sends each faction’s number. Name them as they appear in game.') }}</flux:text>

                @foreach ($factionNames as $id => $factionName)
                    <flux:input
                        wire:key="faction-{{ $id }}"
                        wire:model="factionNames.{{ $id }}"
                        :label="__('Faction :id', ['id' => $id])"
                        required
                    />
                @endforeach
            </div>
        @elseif ($step === 3)
            <div class="space-y-6" data-test="setup-step-losses">
                <flux:text>{{ __('Each destroyed building costs its alliance a share of its spice. Alliance Centers unlock ancillary buildings as they level up, so the count of ancillaries is read from the game for each alliance on every refresh.') }}</flux:text>

                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:input wire:model="lossMain" type="number" step="0.01" min="0" max="100" :label="__('Main building (%)')" :description="__('Destroying it also wins the battle.')" required />
                    <flux:input wire:model="lossAncillary" type="number" step="0.01" min="0" max="100" :label="__('Each ancillary (%)')" required />
                </div>

                <flux:input wire:model="maxAncillaries" type="number" min="0" max="10" :label="__('Most ancillary buildings')" :description="__('Used when the game does not say how many an alliance has.')" class="sm:max-w-48" required />
            </div>
        @else
            <div class="space-y-4" data-test="setup-step-review">
                <flux:table>
                    <flux:table.rows>
                        <flux:table.row>
                            <flux:table.cell>{{ __('Name') }}</flux:table.cell>
                            <flux:table.cell>{{ $name }}</flux:table.cell>
                        </flux:table.row>
                        <flux:table.row>
                            <flux:table.cell>{{ __('Game season') }}</flux:table.cell>
                            <flux:table.cell>{{ $gameSeasonId !== '' ? $gameSeasonId : __('Filled in by the first refresh') }}</flux:table.cell>
                        </flux:table.row>
                        @foreach ($factionNames as $id => $factionName)
                            <flux:table.row :key="'review-faction-'.$id">
                                <flux:table.cell>{{ __('Faction :id', ['id' => $id]) }}</flux:table.cell>
                                <flux:table.cell>{{ $factionName }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                        <flux:table.row>
                            <flux:table.cell>{{ __('Spice lost') }}</flux:table.cell>
                            <flux:table.cell>
                                {{ __(':main% main building, :ancillary% per ancillary, up to :count ancillaries (:max% full wipe)', [
                                    'main' => $lossMain,
                                    'ancillary' => $lossAncillary,
                                    'count' => $maxAncillaries,
                                    'max' => is_numeric($lossMain) && is_numeric($lossAncillary) && is_numeric($maxAncillaries) ? (float) $lossMain + (float) $lossAncillary * (int) $maxAncillaries : '—',
                                ]) }}
                            </flux:table.cell>
                        </flux:table.row>
                    </flux:table.rows>
                </flux:table>

                <flux:text class="text-zinc-500 dark:text-zinc-400">
                    {{ __('Spice per hour is not set here: it is measured for each alliance from its spice between refreshes, so it follows each alliance’s level-ups.') }}
                </flux:text>

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>{{ $errors->first() }}</flux:callout.text>
                    </flux:callout>
                @endif
            </div>
        @endif

        <div class="flex items-center justify-between gap-2">
            <div>
                @if ($step > 1)
                    <flux:button type="button" wire:click="back" icon="arrow-left">{{ __('Back') }}</flux:button>
                @else
                    <flux:button :href="route('season.index')" variant="ghost" wire:navigate>{{ __('Cancel') }}</flux:button>
                @endif
            </div>

            @if ($step === count($this->steps))
                <flux:button type="submit" variant="primary" icon="check" data-test="setup-save">
                    {{ $this->editing ? __('Save season') : __('Set up season') }}
                </flux:button>
            @else
                <flux:button type="submit" variant="primary" icon:trailing="arrow-right" data-test="setup-next">{{ __('Next') }}</flux:button>
            @endif
        </div>
    </form>
</section>
