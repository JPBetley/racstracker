<?php

namespace App\Jobs\GameAccounts;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\DeviceBinding;

/**
 * Have the game email a verification code to the account being bound.
 */
class SendBindCode extends GameBindingStep
{
    protected function claims(): GameBindingStatus
    {
        return GameBindingStatus::SendingCode;
    }

    protected function run(): void
    {
        $guest = app(DeviceBinding::class)->requestCode($this->binding->email);

        $this->binding->update([
            'status' => GameBindingStatus::CodeSent,
            'device_id' => $guest->deviceId,
            'guest_uid' => $guest->gameUid,
            'guest_token' => $guest->accessToken,
            'guest_zone' => $guest->zone,
            'code_sent_at' => now(),
            'error' => null,
        ]);
    }
}
