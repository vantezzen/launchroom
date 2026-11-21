<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * What started a wake or a hibernation (protocol HibernationTrigger).
 */
enum HibernationTrigger: string
{
    case Idle = 'idle';
    case Manual = 'manual';
    case Request = 'request';
    case Change = 'change';
    case Schedule = 'schedule';
    case Task = 'task';
    case Policy = 'policy';
    case Edge = 'edge';

    /** "Woke on a request", "Woke for a deploy", … */
    public function wokeText(): string
    {
        return match ($this) {
            self::Idle, self::Request => 'on a request',
            self::Manual => 'with Wake now',
            self::Change => 'for a deploy',
            self::Schedule => 'for a scheduled run',
            self::Task => 'for a task',
            self::Policy => 'because hibernation was turned off',
            self::Edge => "because the server's edge couldn't hold requests",
        };
    }
}
