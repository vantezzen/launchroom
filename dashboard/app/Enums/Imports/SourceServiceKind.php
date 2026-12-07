<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What a service at the source is (docs/25 §3): an app built from git, a
 * static site, a background worker, a scheduled job, a prebuilt image or a
 * Compose stack.
 */
enum SourceServiceKind: string
{
    case App = 'app';
    case StaticSite = 'static';
    case Worker = 'worker';
    case Cron = 'cron';
    case Image = 'image';
    case Compose = 'compose';
    /** A backend that becomes one of launchroom's templates (a Supabase project). */
    case Template = 'template';
}
