<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Enums\Security\AutoFixState;

/**
 * AutoFix's answer for one finding: the state and the sentence the
 * finding's rule list shows (rule A9, docs/22 §5.2).
 */
final readonly class AutoFixCoverage
{
    public function __construct(
        public AutoFixState $state,
        public string $label,
    ) {}

    public function covers(): bool
    {
        return $this->state->covers();
    }
}
