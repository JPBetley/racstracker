<?php

namespace App\LastWar\Game;

/**
 * The guest a fresh device logged in as while asking for a verification code.
 *
 * The game refuses to create a second guest on the same device (E011), so a later
 * session must log back in as this guest to redeem the code.
 */
final readonly class GuestDevice
{
    public function __construct(
        public string $deviceId,
        public string $gameUid,
        public ?string $accessToken,
        public string $zone,
    ) {}
}
