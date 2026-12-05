<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * "Deploy the image nginx:alpine" (New project, U04): what launchroom read
 * from the registry before the project exists. `status` is `found`,
 * `not_found` (no such image or tag, or it's private), `needs_sign_in` (a
 * registry launchroom only reads with saved sign-in details, D91) or
 * `unavailable` (the registry didn't answer; the deploy may still work).
 */
final class ImageInspectionData extends Data
{
    /**
     * @param  list<int>  $ports  TCP ports the image declares (`EXPOSE`), lowest first
     */
    public function __construct(
        /** The reference as typed, trimmed (`nginx:alpine`). */
        public string $image,
        /** `docker.io/library/nginx:alpine`. */
        public string $canonical,
        public string $registry,
        /** "Docker Hub", "GitHub", or the host. */
        public string $registryLabel,
        #[LiteralTypeScriptType("'found' | 'not_found' | 'needs_sign_in' | 'unavailable'")]
        public string $status,
        /** A suggested service name (`nginx`). */
        public string $name,
        public array $ports,
        /** The port to suggest: a usual web port among `ports`, else the lowest; null without any. */
        public ?int $port,
        /** Read with the team's saved sign-in details. */
        public bool $private,
        public ?string $message,
    ) {}
}
