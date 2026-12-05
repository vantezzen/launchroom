<?php

declare(strict_types=1);

namespace App\Data\Broadcasts;

use App\Enums\Imports\ImportRunStatus;
use Spatie\LaravelData\Data;

/**
 * Payload of `import.changed` on `imports.<team>` (docs/25 §6.4): which run
 * changed and its status. A nudge only: the pages reload their props.
 * `notice` is set once when the run finished or started waiting on the
 * user, for a toast.
 */
final class ImportChangedData extends Data
{
    public function __construct(
        public string $teamId,
        public string $runId,
        public ImportRunStatus $status,
        /** finished | needs_you */
        public ?string $notice = null,
    ) {}
}
