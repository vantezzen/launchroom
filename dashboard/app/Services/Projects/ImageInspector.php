<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Data\Projects\ImageInspectionData;
use App\Services\AppUpdates\ImageRegistry;
use App\Services\Registry\UpstreamAuth;
use App\Services\Registry\UpstreamRegistryError;
use App\Support\Images\ImageReference;
use App\Support\Slug;

/**
 * "Deploy the image nginx:alpine" (New project, U04): before a project
 * exists, reads the image's registry for whether it exists and which ports
 * it declares, so the port is "Detected from the image" instead of a blank
 * field. Images on a public registry host are read anonymously (D129); a
 * local or private host only with the team's saved sign-in details (D91),
 * the same rule deploying follows. Lookups go through ImageRegistry's caches and its hold on
 * registries that limit requests. Never throws for a registry's answer: a
 * failed lookup is a status the page explains.
 */
final readonly class ImageInspector
{
    /** Ports that usually serve a website, in the order we prefer them. */
    private const array WEB_PORTS = [80, 8080, 3000, 8000, 5000, 4000, 8888, 9000, 2368, 5678];

    private const array REGISTRY_LABELS = [
        'docker.io' => 'Docker Hub',
        'ghcr.io' => 'GitHub',
        'quay.io' => 'Quay',
        'lscr.io' => 'LinuxServer',
        'registry.gitlab.com' => 'GitLab',
        'mcr.microsoft.com' => 'Microsoft',
        'public.ecr.aws' => 'Amazon ECR Public',
    ];

    public function __construct(
        private ImageRegistry $registry,
    ) {}

    public function inspect(int $teamId, ImageReference $reference, string $typed): ImageInspectionData
    {
        $auth = $this->registry->auth($teamId, $reference);

        if (! $auth instanceof UpstreamAuth) {
            return $this->result($reference, $typed, 'needs_sign_in', message: "{$reference->registry} isn’t a public registry address, so launchroom reads it only with sign-in details. Add them in Settings → Private registries.");
        }

        try {
            $digest = $reference->digest ?? $this->registry->digest($auth, $reference, $reference->tag ?? 'latest');

            if ($digest === null) {
                return $this->result($reference, $typed, 'not_found', message: $this->notFound($reference));
            }

            $ports = $this->registry->exposedPorts($auth, $reference, $digest);

            return $this->result($reference, $typed, 'found', $ports, private: ! $auth->isAnonymous());
        } catch (UpstreamRegistryError $e) {
            return match ($e->kind) {
                // Anonymous pulls of a private or missing repository answer 401 on Docker Hub.
                UpstreamRegistryError::NOT_FOUND, UpstreamRegistryError::UNAUTHORIZED, UpstreamRegistryError::FORBIDDEN => $this->result($reference, $typed, 'not_found', message: $this->notFound($reference, $auth->isAnonymous())),
                default => $this->result($reference, $typed, 'unavailable', message: "{$reference->registry} didn’t answer, so the port isn’t known yet. You can still deploy."),
            };
        }
    }

    /**
     * @param  list<int>  $ports
     */
    private function result(ImageReference $reference, string $typed, string $status, array $ports = [], bool $private = false, ?string $message = null): ImageInspectionData
    {
        return new ImageInspectionData(
            image: $typed,
            canonical: $reference->canonical(),
            registry: $reference->registry,
            registryLabel: self::REGISTRY_LABELS[$reference->registry] ?? $reference->registry,
            status: $status,
            name: self::serviceName($reference),
            ports: $ports,
            port: self::suggestedPort($ports),
            private: $private,
            message: $message,
        );
    }

    /**
     * The port to suggest: the first usual web port the image declares,
     * else its lowest (443 only when it declares nothing else).
     *
     * @param  list<int>  $ports
     */
    public static function suggestedPort(array $ports): ?int
    {
        foreach (self::WEB_PORTS as $port) {
            if (in_array($port, $ports, true)) {
                return $port;
            }
        }

        $plain = array_values(array_filter($ports, static fn (int $port): bool => $port !== 443));

        return $plain[0] ?? $ports[0] ?? null;
    }

    /** `ghcr.io/umami-software/umami:postgresql-latest` → `umami`. */
    public static function serviceName(ImageReference $reference): string
    {
        $last = basename($reference->repository);

        return Slug::from($last);
    }

    private function notFound(ImageReference $reference, bool $anonymous = true): string
    {
        $label = self::REGISTRY_LABELS[$reference->registry] ?? $reference->registry;
        $name = $reference->repository.($reference->tag !== null ? ':'.$reference->tag : '');
        $name = str_starts_with($name, 'library/') ? substr($name, 8) : $name;

        return $anonymous
            ? "launchroom couldn’t find {$name} on {$label}. Check the name and tag, or add sign-in details in Settings → Private registries if it’s private."
            : "launchroom couldn’t find {$name} on {$label} with the team’s sign-in details.";
    }
}
