<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\StatusTone;
use Spatie\LaravelData\Data;

/**
 * The run-level summary once a run ended (docs/25 §6.3 Done).
 */
final class ImportDoneData extends Data
{
    /**
     * @param  list<ImportDoneRowData>  $rows  worst first
     * @param  list<string>  $staysAtSource  what stays on the old platform, one sentence each
     * @param  list<ImportUrlMapData>  $urlMap  copied buckets: where their files were and are addressed, and the columns that still link to the old place (D144)
     */
    public function __construct(
        /** The worst row's tone: the header is never greener than it. */
        public StatusTone $tone,
        public string $title,
        public array $rows,
        public array $staysAtSource,
        /** Imported domains that still point at the old platform. */
        public int $domainsToSwitch,
        public bool $tokenDeleted,
        /** Where to revoke the token at the source. */
        public string $revokeHint,
        public array $urlMap = [],
    ) {}
}
