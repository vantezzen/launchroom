<?php

declare(strict_types=1);

namespace App\Enums\External;

/**
 * The outcome of an external service's read-only check (D159).
 */
enum ExternalCheckState: string
{
    /** The provider accepted the values. */
    case Passed = 'passed';

    /** The provider refused them, or couldn't be reached. */
    case Failed = 'failed';

    /** Nothing to check from the dashboard (databases, key/values). */
    case NotChecked = 'not_checked';
}
