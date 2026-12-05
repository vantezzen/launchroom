<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What an open Needs-you question holds back (docs/25 §6.2): the start of
 * the run, the project's deploy step, the database's copy step, or nothing
 * (the plan's default answer applies).
 */
enum NeedsYouWait: string
{
    case Start = 'start';
    case Deploy = 'deploy';
    case Copy = 'copy';
    case Nothing = 'nothing';
}
