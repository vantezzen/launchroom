<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use App\Data\Protocol\V1\SecurityPatch;
use App\Data\Protocol\V1\SecurityPatchResult;
use App\Enums\Security\PatchOutcome;
use App\Enums\Security\PatchSkipReason;
use App\Support\Security\PatchRules;
use Spatie\LaravelData\Data;

/**
 * One row of the deployment page's "Security updates" (D140): what the
 * build was asked to patch and what it did, with the sentence the build log
 * shows ("package-lock.json wants nanoid 3.3.6; this build uses 3.3.8
 * instead. Update your lockfile next time you work on this project.").
 */
final class DeploymentSecurityPatchData extends Data
{
    public function __construct(
        /** "nanoid", "laravel/framework", "Node.js". */
        public string $name,
        public string $ecosystem,
        public bool $runtime,
        public string $from,
        public string $fixed,
        /** The version the build installs (applied only). */
        public ?string $to,
        /** Null while the build hasn't reported. */
        public ?PatchOutcome $status,
        public ?PatchSkipReason $reason,
        /** The repository file that still asks for `from`. */
        public ?string $source,
        public string $sentence,
        /** PHP and FrankenPHP: the build ran on the newest image of the line, which is the update. */
        public bool $rebuild = false,
    ) {}

    public static function waiting(SecurityPatch $patch): self
    {
        return new self(self::label($patch->ecosystem, $patch->name), $patch->ecosystem, $patch->isRuntime() || PatchRules::isRebuild($patch->ecosystem, $patch->name), $patch->version, $patch->fixed, null, null, null, null, 'Checked during the build.');
    }

    /** A runtime the rebuild itself updates (PatchRules::REBUILDS), once the build finished. */
    public static function rebuilt(SecurityPatch $patch): self
    {
        $name = self::label($patch->ecosystem, $patch->name);

        return new self($name, $patch->ecosystem, true, $patch->version, $patch->fixed, null, null, null, null, "This build ran on the newest {$name} image, which brings {$patch->fixed} or newer once it’s released for this line. The next image check shows the version it runs.", rebuild: true);
    }

    public static function of(SecurityPatchResult $result): self
    {
        $runtime = PatchRules::isRuntime($result->ecosystem, $result->name);
        $name = self::label($result->ecosystem, $result->name);

        return new self($name, $result->ecosystem, $runtime, $result->version, $result->fixed, $result->to, $result->status, $result->reason, $result->source, self::sentence($result, $name, $runtime));
    }

    /** The sentence of the build log (launchroomd `secpatch.Describe`). */
    public static function sentence(SecurityPatchResult $result, string $name, bool $runtime): string
    {
        if ($result->status === PatchOutcome::Skipped) {
            return 'Not updated: '.($result->reason?->label() ?? 'the build skipped it').'.';
        }

        if ($runtime) {
            return $result->source !== null
                ? "{$result->source} asks for {$name} {$result->version}; this build uses {$result->to} instead, which fixes a security issue. Update {$result->source} next time you work on this project."
                : "This build uses {$name} {$result->to} instead of {$result->version}, which fixes a security issue.";
        }

        $source = $result->source ?? 'The lockfile';

        return "{$source} wants {$name} {$result->version}; this build uses {$result->to} instead. Update your lockfile next time you work on this project.";
    }

    public static function label(string $ecosystem, string $name): string
    {
        return match (true) {
            $ecosystem === 'binary' && $name === 'node' => 'Node.js',
            $ecosystem === 'binary' && $name === 'python' => 'Python',
            $ecosystem === 'binary' && $name === 'ruby' => 'Ruby',
            $ecosystem === 'go' && $name === 'stdlib' => 'Go',
            $ecosystem === 'binary' && $name === 'php' => 'PHP',
            $ecosystem === 'binary' && $name === 'frankenphp' => 'FrankenPHP',
            default => $name,
        };
    }
}
