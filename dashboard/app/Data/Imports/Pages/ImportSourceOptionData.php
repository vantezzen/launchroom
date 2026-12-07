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
        /** A reader exists; the rest show as not available yet. */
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
        /** What to pick when creating the token ("Give it the read-protected scope."). */
        public ?string $tokenNote = null,
        /** The source's own command that creates the token, when it has one. */
        public ?string $tokenCommand = null,
        /** Hosted platforms with teams: the optional field that limits the import to one ("Team"). */
        public ?string $scopeLabel = null,
        public ?string $scopeHint = null,
        public ?string $scopePlaceholder = null,
        /** The user guide's section for this platform, a path under the docs ("migrate/from-another-platform#heroku"). */
        public string $docs = 'migrate/from-another-platform',
        /** Platforms with only a dashboard login (CapRover): the optional two-factor code field for the one sign-in. */
        public ?string $codeLabel = null,
        public ?string $codeHint = null,
    ) {}
}
