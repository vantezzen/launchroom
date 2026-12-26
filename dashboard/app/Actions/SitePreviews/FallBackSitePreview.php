<?php

declare(strict_types=1);

namespace App\Actions\SitePreviews;

use App\Enums\SitePreviewSource;
use App\Models\SitePreview;
use App\Services\Projects\FaviconFetcher;
use App\Services\SitePreviews\SitePreviewStore;
use App\Support\Images\IconImage;
use App\Support\Images\PreviewImage;

/**
 * The site preview without a capture (D166): one look at the home page
 * through FaviconFetcher (SafeHttpClient rules) for its og:image, icon and
 * title. og:image → `og_image`, else an icon or a title → `icon`, else
 * nothing (`source` null). The icon is kept with an og:image too, for the
 * card's corner.
 */
final readonly class FallBackSitePreview
{
    public function __construct(
        private FaviconFetcher $fetcher,
        private SitePreviewStore $store,
    ) {}

    public function handle(SitePreview $preview): void
    {
        if ($preview->isFinished()) {
            return;
        }

        $deployment = $preview->deployment;
        $facts = $this->fetcher->site($preview->host);
        $columns = ['title' => $facts->title, 'final_url' => $facts->finalUrl === null ? null : mb_substr($facts->finalUrl, 0, 2048), 'finished_at' => now()];

        if ($facts->shareImage instanceof PreviewImage) {
            $columns = [...$columns, ...$this->store->putImage($deployment, $facts->shareImage), 'source' => SitePreviewSource::OgImage];
        }

        if ($facts->icon instanceof IconImage) {
            $columns = [...$columns, ...$this->store->putIcon($deployment, $facts->icon)];
        }

        if (! isset($columns['source']) && ($facts->icon instanceof IconImage || $facts->title !== null)) {
            $columns['source'] = SitePreviewSource::Icon;
        }

        $preview->forceFill($columns)->save();
        $this->store->prune($preview, $deployment);
    }
}
