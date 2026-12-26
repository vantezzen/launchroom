<?php

declare(strict_types=1);

namespace App\Actions\SitePreviews;

use App\Data\Protocol\V1\ScreenshotResult;
use App\Enums\DaemonTaskStatus;
use App\Enums\SitePreviewSource;
use App\Jobs\SitePreviews\SitePreviewFallbackJob;
use App\Models\DaemonTask;
use App\Models\SitePreview;
use App\Services\SitePreviews\SitePreviewStore;
use App\Support\Images\InvalidImage;
use App\Support\Images\PreviewImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A `screenshot` task finished (D166): a capture is rebuilt by
 * {@see PreviewImage} and stored; anything else (skipped, failed, refused
 * picture, a page that ended up on this dashboard) goes to the fallback.
 */
final readonly class RecordSitePreview
{
    public function __construct(
        private SitePreviewStore $store,
    ) {}

    public function handle(DaemonTask $task): void
    {
        $preview = SitePreview::query()->where('capture_task_id', $task->id)->with('deployment')->first();

        if (! $preview instanceof SitePreview || $preview->isFinished()) {
            return;
        }

        $result = $task->status === DaemonTaskStatus::Succeeded ? $task->result?->screenshot : null;
        $image = $this->image($result);

        if (! $image instanceof PreviewImage || ! $result instanceof ScreenshotResult) {
            $reason = $result instanceof ScreenshotResult ? ($result->reason ?? 'browser') : 'task';
            $preview->forceFill(['skip_reason' => $reason])->save();
            dispatch(new SitePreviewFallbackJob($preview->id));

            return;
        }

        $columns = $this->store->putImage($preview->deployment, $image);

        DB::transaction(static function () use ($preview, $columns, $result): void {
            $preview->forceFill([
                ...$columns,
                'source' => SitePreviewSource::Capture,
                'skip_reason' => null,
                'title' => $result->title === null ? null : mb_substr($result->title, 0, 200),
                'final_url' => $result->finalUrl === null ? null : mb_substr($result->finalUrl, 0, 2048),
                'finished_at' => now(),
            ])->save();
        });

        $this->store->prune($preview, $preview->deployment);
    }

    private function image(?ScreenshotResult $result): ?PreviewImage
    {
        if (! $result instanceof ScreenshotResult || $result->outcome !== 'captured' || $result->image === null || $this->endsOnDashboard($result->finalUrl)) {
            return null;
        }

        $bytes = base64_decode($result->image, true);

        if ($bytes === false || ! str_starts_with($bytes, 'RIFF')) {
            return null;
        }

        try {
            return PreviewImage::sanitize($bytes);
        } catch (InvalidImage $e) {
            Log::info('Site preview capture refused.', ['reason' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * A page that redirected to this dashboard (a sign-in) is never kept.
     */
    private function endsOnDashboard(?string $finalUrl): bool
    {
        $host = $finalUrl === null ? null : parse_url($finalUrl, PHP_URL_HOST);
        $dashboard = parse_url(config()->string('app.url'), PHP_URL_HOST);

        return is_string($host) && is_string($dashboard) && strtolower($host) === strtolower($dashboard);
    }
}
