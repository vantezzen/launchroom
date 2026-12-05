<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * Everything one reader found at a source, normalized (docs/25 §3): the
 * only thing the planner reads. It holds no values: every secret-capable
 * field is a ref into the run's App\Support\Imports\SealedValues, so the
 * inventory can be stored, compared and shown as it is.
 *
 * Refs (`ref` fields) are the source's own stable ids; they key links,
 * choices and `services.imported_from`.
 */
final class SourceInventory extends Data
{
    /**
     * @param  list<SourceProject>  $projects
     * @param  list<string>  $sourceHosts  host names (or suffixes, `.railway.internal`) that mean "still at the source" in a value
     * @param  list<string>  $warnings  one sentence each: what the reader couldn't read
     */
    public function __construct(
        public ImportSourceKind $source,
        /** The account or team name the token belongs to (display). */
        public string $account,
        /** When it was read (ISO 8601). */
        public string $readAt,
        public array $projects = [],
        public array $sourceHosts = [],
        public array $warnings = [],
    ) {}
}
