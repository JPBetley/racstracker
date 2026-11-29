<?php

namespace App\Jobs\GameAccounts;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\DeviceBinding;
use App\LastWar\Game\Exceptions\CommandFailedException;
use App\LastWar\Game\Exceptions\GameClientException;
use App\Models\GameAccountBinding;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

/**
 * Trade the emailed code for the account's credentials and store them on the team.
 *
 * Encrypted on the queue because the payload carries the code.
 */
class RedeemBindCode extends GameBindingStep implements ShouldBeEncrypted
{
    public function __construct(GameAccountBinding $binding, public string $code)
    {
        parent::__construct($binding);
    }

    protected function claims(): GameBindingStatus
    {
        return GameBindingStatus::Verifying;
    }

    protected function run(): void
    {
        $account = app(DeviceBinding::class)->redeemCode(
            $this->binding->guest(),
            $this->binding->email,
            $this->code,
            $this->binding->team,
        );

        $this->binding->update([
            'status' => GameBindingStatus::Bound,
            'game_uid' => $account->game_uid,
            'zone' => $account->zone,
            'error' => null,
        ]);
    }

    protected function explain(GameClientException $e): string
    {
        if ($e instanceof CommandFailedException && $e->command === 'account.login.new') {
            return __('The game did not accept that code (error :code). Check it against the newest email, or send a new code.', [
                'code' => $e->errorCode,
            ]);
        }

        return $e->getMessage();
    }
}
