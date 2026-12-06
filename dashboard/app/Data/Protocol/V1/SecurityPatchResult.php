<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Security\PatchOutcome;
use App\Enums\Security\PatchSkipReason;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * BuildSummary `securityPatches[]` (protocol SecurityPatchResult, D140):
 * the patch as sent, and what the build did with it. `source` is the
 * repository file that still asks for `version` (the lockfile, or the file
 * that pins the runtime).
 */
final class SecurityPatchResult extends Data
{
    public function __construct(
        #[In(['npm', 'packagist', 'binary', 'go'])]
        public string $ecosystem,
        #[Max(256), Regex(Grammar::PATCH_NAME)]
        public string $name,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $version,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $fixed,
        public PatchOutcome $status,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public ?string $to = null,
        public ?PatchSkipReason $reason = null,
        #[Max(1024), Regex(Grammar::REL_PATH)]
        public ?string $source = null,
    ) {}

    public function key(): string
    {
        return "{$this->ecosystem} {$this->name} {$this->version}";
    }

    public function patch(): SecurityPatch
    {
        return new SecurityPatch($this->ecosystem, $this->name, $this->version, $this->fixed);
    }
}
