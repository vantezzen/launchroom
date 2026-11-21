<?php

declare(strict_types=1);

namespace App\Enums\Traces;

/**
 * What the hibernation module did with a traced request (docs/23 tag 0x12,
 * docs/24 §6.4): the outcome byte of the trace's `wake` field.
 */
enum TraceWake: string
{
    /** Held while the service woke, then passed on. */
    case Woke = 'woke';
    case WakeScreen = 'wake_screen';
    /** Its server was short on memory. */
    case Refused = 'refused';
    /** Still starting after 30 s. */
    case TimedOut = 'timed_out';
    /** The health path, answered without waking it. */
    case HealthAnswer = 'health_answer';

    public static function fromByte(int $value): ?self
    {
        return match ($value) {
            1 => self::Woke,
            2 => self::WakeScreen,
            3 => self::Refused,
            4 => self::TimedOut,
            5 => self::HealthAnswer,
            default => null,
        };
    }
}
