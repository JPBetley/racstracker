<?php

namespace Database\Factories;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\DeviceBinding;
use App\Models\GameAccountBinding;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GameAccountBinding>
 */
class GameAccountBindingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'email' => fake()->safeEmail(),
            'status' => GameBindingStatus::SendingCode,
        ];
    }

    /**
     * A bind whose code has been emailed and is waiting to be entered.
     */
    public function codeSent(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GameBindingStatus::CodeSent,
            'device_id' => DeviceBinding::newDeviceId(),
            'guest_uid' => (string) fake()->numerify('#############'),
            'guest_token' => fake()->sha256(),
            'guest_zone' => 'APS'.fake()->numberBetween(1, 999),
            'code_sent_at' => now(),
        ]);
    }

    /**
     * A bind whose credentials are stored, waiting on the connection test.
     */
    public function bound(): static
    {
        return $this->codeSent()->state(fn (array $attributes) => [
            'status' => GameBindingStatus::Bound,
            'game_uid' => (string) fake()->numerify('#############'),
            'zone' => 'APS'.fake()->numberBetween(1, 999),
        ]);
    }
}
