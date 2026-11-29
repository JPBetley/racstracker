<?php

namespace App\Actions\Season;

use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveSeasonSetup
{
    /**
     * Create a season from the Season Setup wizard, or update the one being edited.
     *
     * Loss shares arrive as percentages (10 for 10%) and are stored as fractions.
     *
     * @param  array{name: string, game_season_id: int|string|null, faction_names: array<int|string, string>, loss_main: float|string, loss_ancillary: float|string, max_ancillaries: int|string}  $input
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $user, array $input, ?Season $season = null): Season
    {
        Gate::forUser($user)->authorize('manageSeason', $team);

        $factionIds = array_keys(config('season.rankings'));

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:60'],
            'game_season_id' => [
                'nullable', 'integer', 'min:1', 'max:999',
                Rule::unique('seasons')->where('team_id', $team->id)->ignore($season?->id),
            ],
            'faction_names' => ['required', 'array:'.implode(',', $factionIds)],
            ...collect($factionIds)->mapWithKeys(fn (int $id): array => ["faction_names.{$id}" => ['required', 'string', 'max:40']])->all(),
            'loss_main' => ['required', 'numeric', 'min:0', 'max:100'],
            'loss_ancillary' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_ancillaries' => ['required', 'integer', 'min:0', 'max:10'],
        ], [
            'game_season_id.unique' => __('That season is already set up. Edit it instead.'),
        ], [
            'game_season_id' => __('game season'),
            ...collect($factionIds)->mapWithKeys(fn (int $id): array => ["faction_names.{$id}" => __('faction :id name', ['id' => $id])])->all(),
            'loss_main' => __('main building loss'),
            'loss_ancillary' => __('ancillary loss'),
            'max_ancillaries' => __('ancillary buildings'),
        ])->validate();

        $attributes = [
            'name' => trim($data['name']),
            'game_season_id' => $data['game_season_id'] === null || $data['game_season_id'] === '' ? null : (int) $data['game_season_id'],
            'faction_names' => collect($factionIds)->mapWithKeys(fn (int $id): array => [$id => trim($data['faction_names'][$id])])->all(),
            'loss_main' => round((float) $data['loss_main'] / 100, 4),
            'loss_ancillary' => round((float) $data['loss_ancillary'] / 100, 4),
            'max_ancillaries' => (int) $data['max_ancillaries'],
        ];

        if ($season !== null) {
            $season->update($attributes);

            return $season;
        }

        return $team->seasons()->create($attributes);
    }
}
