<?php

namespace App\Jobs\GameAccounts;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\Exceptions\GameClientException;
use App\LastWar\Game\GameClient;

/**
 * Log the newly bound account in once and note which alliance it belongs to.
 *
 * This is a real login, so it kicks the account off any other device.
 */
class TestGameAccount extends GameBindingStep
{
    protected function claims(): GameBindingStatus
    {
        return GameBindingStatus::Testing;
    }

    protected function run(): void
    {
        $account = $this->binding->team->gameAccount;

        if ($account === null) {
            throw new GameClientException(__('This team has no bound game account any more. Start the setup again.'));
        }

        $session = app(GameClient::class)->connect($account);
        $session->close();

        $this->binding->update([
            'status' => GameBindingStatus::Ready,
            'game_uid' => $session->gameUid,
            'zone' => $session->zone,
            'alliance_id' => $session->allianceId(),
            'error' => null,
        ]);
    }
}
