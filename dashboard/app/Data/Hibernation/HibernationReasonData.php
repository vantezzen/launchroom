<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationFix;
use Spatie\LaravelData\Data;

/**
 * Why a service or a preview can't hibernate, in words, and where its fix is
 * (docs/24 §3.2); a static site (D149) has no fix.
 */
final class HibernationReasonData extends Data
{
    public function __construct(
        public HibernationBlocker $code,
        public string $text,
        public ?HibernationFix $fix,
    ) {}
}
