<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * What the hibernation task asks for (protocol HibernationAction, docs/24 §2.4).
 */
enum HibernationAction: string
{
    case Wake = 'wake';
    case Hibernate = 'hibernate';
}
