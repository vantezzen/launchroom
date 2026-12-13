<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Data;

/**
 * NodeState `staticSites[]` (edges with the `edgeStatic` feature, D149): a
 * static build an edge keeps on disk. launchroomd pulls `image` (a
 * digest-pinned app image in launchroom's registry), copies `root` out of it
 * and serves the files from routes' `static`; a site that leaves the list is
 * deleted. `id` is {@see self::idFor()} of the image and root.
 */
final class StaticSiteSpec extends Data
{
    public function __construct(
        public string $id,
        public string $image,
        public string $root,
        /** `svc_` id (launchroomd's logs only). */
        public string $service,
    ) {}

    /**
     * The content address launchroomd checks: lowercase hex SHA-256 of
     * "<image>\n<root>" (state.StaticSiteIDFor). A promotion or a rollback
     * of the same image reuses the files.
     */
    public static function idFor(string $image, string $root): string
    {
        return hash('sha256', $image."\n".$root);
    }

    /**
     * @return array{id: string, image: string, root: string, service: string}
     */
    public function toProtocol(): array
    {
        return ['id' => $this->id, 'image' => $this->image, 'root' => $this->root, 'service' => $this->service];
    }
}
