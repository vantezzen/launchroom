<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * The two screens of an import in planning (docs/25 §6.3): Choose what to
 * import, then Review the plan and answer what Needs input.
 */
enum ImportPlanStep: string
{
    case Choose = 'choose';
    case Review = 'review';
}
