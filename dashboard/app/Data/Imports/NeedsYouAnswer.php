<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\NeedsYouChoice;
use Spatie\LaravelData\Data;

/**
 * The answer to one Needs-you question. Which field goes with the choice is
 * named on App\Enums\Imports\NeedsYouChoice; a pasted value is never here,
 * only its vault ref.
 */
final class NeedsYouAnswer extends Data
{
    public function __construct(
        public string $questionId,
        public NeedsYouChoice $choice,
        public ?string $valueRef = null,
        /** A project name (rename) or a cron expression (set_schedule). */
        public ?string $text = null,
        /** A server's public id (`srv_…`). */
        public ?string $serverId = null,
        /** A picker repository id (`ghr_…`, `gir_…`). */
        public ?string $repositoryId = null,
    ) {}
}
