<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportSourceGroup;
use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * One tile of the Source step and its Connect form (docs/25 §6.3): what
 * comes across, where to find the token, what launchroom can do with it.
 */
final class ImportSourceOptionData extends Data
{
    /**
     * @param  list<string>  $scopes  "What launchroom can do with it": read-only rows, one sentence each
     */
    public function __construct(
        public ImportSourceKind $kind,
        public string $label,
        public ImportSourceGroup $group,
        /** A reader exists (phase 1: Dokploy, Coolify, Railway); the rest show as not available yet. */
        public bool $available,
        /** One line of what comes across. */
        public string $summary,
        /** Self-hosted panels: the form asks for the panel's address. */
        public bool $needsBaseUrl,
        public ?string $baseUrlPlaceholder,
        /** "API key", "Account token". */
        public string $tokenLabel,
        /** Where to find it, as a path ("Settings → Profile → API/CLI"). */
        public string $tokenWhere,
        public array $scopes,
        /** "launchroom only reads from Dokploy. Nothing there is changed." */
        public string $readOnly,
        /** A step at the source before the token works (Coolify: turn on API access). */
        public ?string $prerequisite = null,
    ) {}
}
