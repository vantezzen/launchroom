<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * BuildInputs `securityPatches[]` (protocol SecurityPatch, D140): move a
 * package or runtime from the version the service's live image runs to the
 * fixed one or a newer release of the same line. Dependencies: npm and
 * Composer; runtimes as the inventory names them (`binary` node, python,
 * ruby; `go` stdlib).
 */
final class SecurityPatch extends Data
{
    /** Runtimes a build can move to a newer patch release, by ecosystem (launchroomd `state.PatchRuntimes`). */
    public const array RUNTIMES = ['binary' => ['node', 'python', 'ruby'], 'go' => ['stdlib']];

    public function __construct(
        #[In(['npm', 'packagist', 'binary', 'go'])]
        public string $ecosystem,
        #[Max(256), Regex(Grammar::PATCH_NAME)]
        public string $name,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $version,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $fixed,
    ) {}

    public function isRuntime(): bool
    {
        return in_array($this->name, self::RUNTIMES[$this->ecosystem] ?? [], true);
    }

    public function key(): string
    {
        return "{$this->ecosystem} {$this->name} {$this->version}";
    }
}
