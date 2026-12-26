<?php

declare(strict_types=1);

namespace App\Data\SitePreviews;

use App\Enums\SitePreviewSource;
use App\Models\SitePreview;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * A deployment's site preview for cards and the deployment page (D166,
 * docs/08 §13). `pending`: the capture or the fallback still runs;
 * otherwise `source` says what there is (null: nothing found). URLs are
 * dashboard paths that check `view` on the deployment, with the content
 * hash as cache buster. `title` is the page's title as plain text.
 */
final class SitePreviewData extends Data
{
    public function __construct(
        public bool $pending,
        public ?SitePreviewSource $source,
        /** The domain the picture shows. */
        public string $host,
        public ?string $imageUrl,
        public ?int $width,
        public ?int $height,
        public ?string $iconUrl,
        public ?string $title,
        /** Why there is no capture: `protected` (never fetched), `off`, or a screenshot reason; null with a capture. */
        public ?string $reason,
        public ?CarbonInterface $takenAt,
    ) {}

    public static function fromModel(SitePreview $preview, string $projectId, string $environmentId, string $deploymentId): self
    {
        $url = static fn (string $kind, ?string $version): ?string => $version === null ? null : route('deployments.site-preview', [
            'project' => $projectId,
            'environment' => $environmentId,
            'deployment' => $deploymentId,
            'kind' => $kind,
            'v' => $version,
        ], false);

        return new self(
            pending: ! $preview->isFinished(),
            source: $preview->source,
            host: $preview->host,
            imageUrl: $url('image', $preview->image_type === null ? null : $preview->image_version),
            width: $preview->width,
            height: $preview->height,
            iconUrl: $url('icon', $preview->icon_type === null ? null : $preview->icon_version),
            title: $preview->title,
            reason: $preview->skip_reason,
            takenAt: $preview->finished_at,
        );
    }
}
