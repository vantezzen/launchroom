<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Environment;

/**
 * How something added on the canvas goes live, in the word its button uses:
 * the first time it is Deploy, afterwards Apply (docs/08 §3, D75).
 */
final class StartHint
{
    public static function for(Environment $environment): string
    {
        return $environment->last_applied_revision_id === null ? 'Deploy to start it.' : 'Apply to start it.';
    }
}
