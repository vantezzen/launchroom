<?php

declare(strict_types=1);

namespace App\Jobs\SitePreviews;

use App\Actions\SitePreviews\FallBackSitePreview;
use App\Models\SitePreview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The site preview fallback off the request path (D166): og:image, else
 * icon and title. One look at the page (FaviconFetcher's 30 s budget);
 * a preview row gone or finished is a no-op.
 */
#[Timeout(60)]
#[Tries(1)]
#[UniqueFor(600)]
final class SitePreviewFallbackJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $sitePreviewId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->sitePreviewId;
    }

    public function handle(FallBackSitePreview $fallBack): void
    {
        $preview = SitePreview::query()->whereKey($this->sitePreviewId)->with('deployment')->first();

        if ($preview instanceof SitePreview) {
            $fallBack->handle($preview);
        }
    }
}
