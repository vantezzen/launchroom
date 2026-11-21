<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * The runtime state of a hibernation group on its server (Report.hibernation[].state).
 */
enum HibernationState: string
{
    case Awake = 'awake';
    /** Stopping the members. */
    case Hibernating = 'hibernating';
    /** Every member is stopped. */
    case Asleep = 'asleep';
    case Waking = 'waking';

    /** The members' memory is free (or being freed). */
    public function isAsleep(): bool
    {
        return $this === self::Asleep || $this === self::Hibernating;
    }
}
