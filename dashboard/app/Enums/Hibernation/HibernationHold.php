<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * Why an awake group doesn't hibernate on its own (Report.hibernation[].hold, docs/24 §4.5).
 */
enum HibernationHold: string
{
    case NoRoute = 'no_route';
    case EdgeUnavailable = 'edge_unavailable';
    case Task = 'task';
    case Changing = 'changing';

    /** Why "Hibernate now" isn't offered, as a sentence about the service. */
    public function text(string $name): string
    {
        return match ($this) {
            self::NoRoute => "No domain on this server reaches {$name}, so nothing could wake it.",
            self::EdgeUnavailable => "The server's edge can't wake {$name} right now.",
            self::Task => "Something is using {$name} right now, such as a console or a backup.",
            self::Changing => "{$name} is being deployed.",
        };
    }

    /**
     * Hibernate now fails on every hold (the task's config_error): never
     * stop a service under a running backup or rollout.
     */
    public function blocksManualHibernation(): bool
    {
        return true;
    }
}
