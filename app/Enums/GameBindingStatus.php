<?php

namespace App\Enums;

/**
 * Where a web wizard bind of a game account stands.
 *
 * The in-flight states (SendingCode, Verifying, Testing) mean a queued job is talking
 * to the game; the others wait on the admin.
 */
enum GameBindingStatus: string
{
    case SendingCode = 'sending_code';
    case CodeSent = 'code_sent';
    case Verifying = 'verifying';
    case Bound = 'bound';
    case Testing = 'testing';
    case Ready = 'ready';
    case Failed = 'failed';

    /**
     * Whether a queued job is working on the bind right now.
     */
    public function inFlight(): bool
    {
        return in_array($this, [self::SendingCode, self::Verifying, self::Testing], true);
    }

    /**
     * The state to fall back to when the job for this state dies, so the admin can retry that step.
     */
    public function retryState(): self
    {
        return match ($this) {
            self::Verifying => self::CodeSent,
            self::Testing => self::Bound,
            default => self::Failed,
        };
    }
}
