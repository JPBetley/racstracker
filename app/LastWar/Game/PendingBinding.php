<?php

namespace App\LastWar\Game;

use App\LastWar\Game\Gsl\GateHandshake;

/**
 * A guest session waiting for the emailed verification code.
 */
final readonly class PendingBinding
{
    public function __construct(
        public GameSession $session,
        public GateHandshake $gate,
        public string $deviceId,
        public string $email,
        public ?string $accessToken = null,
    ) {}

    /**
     * The guest this session is logged in as, so a later session can resume it.
     */
    public function guest(): GuestDevice
    {
        return new GuestDevice($this->deviceId, $this->guestUid(), $this->accessToken, $this->session->zone);
    }

    /**
     * The guest's game uid, wherever the server reported it.
     *
     * A guest logs in with an empty uid and the server assigns one; the login reply
     * and the init push are the places it can show up.
     */
    public function guestUid(): string
    {
        $reply = $this->session->loginReply;
        $user = $this->session->init?->getObject('user');

        foreach ([
            $this->session->gameUid,
            $reply->getObject('p')?->getString('uid'),
            $reply->getObject('p')?->getString('gameUid'),
            $user?->getString('uid'),
            $user?->getString('gameUid'),
            $reply->getString('un'),
        ] as $candidate) {
            if (filled($candidate) && ctype_digit((string) $candidate)) {
                return (string) $candidate;
            }
        }

        return '';
    }

    /**
     * Keep the guest session alive while the user fetches the code.
     */
    public function keepAlive(): void
    {
        $this->session->connection->keepAlive();
    }

    public function cancel(): void
    {
        $this->session->close();
    }
}
