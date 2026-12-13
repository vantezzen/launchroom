<?php

declare(strict_types=1);

namespace App\Enums\StaticSites;

/**
 * How far an edge got with a static site's files (Report.staticSites[].state, D149).
 */
enum StaticSiteState: string
{
    /** The image is being pulled or the files copied. */
    case Pending = 'pending';
    /** The files are complete and served. */
    case Ready = 'ready';
    /** The copy failed; launchroomd retries while the site stays listed. */
    case Failed = 'failed';
}
