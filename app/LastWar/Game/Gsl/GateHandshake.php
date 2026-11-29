<?php

namespace App\LastWar\Game\Gsl;

/**
 * The check-version result: which gate host answered, the RSA key it handed out, and the
 * season its servers are in (`seasonId`; 0 or missing between seasons).
 */
final readonly class GateHandshake
{
    public function __construct(
        public string $host,
        public string $publicKeyPem,
        public string $updateType = '',
        public ?int $seasonId = null,
    ) {}

    /**
     * Whether the gate server says this client build must update before it can play.
     */
    public function forcesUpdate(): bool
    {
        return $this->updateType === '2';
    }
}
