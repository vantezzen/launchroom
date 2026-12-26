<?php

declare(strict_types=1);

namespace App\Actions\SitePreviews;

use App\Models\Deployment;
use App\Models\SitePreview;
use App\Services\SitePreviews\SitePreviewStore;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Daily (D166): keeps the site previews of the newest
 * {@see self::KEEP_PER_SERVICE} deployments per service instance and
 * deletes the rest with their files; then removes directories whose
 * deployment or preview row is gone (deleted projects, environments).
 */
final readonly class PruneSitePreviews
{
    public const int KEEP_PER_SERVICE = 3;

    public function __construct(
        private SitePreviewStore $store,
    ) {}

    public function handle(): int
    {
        $pruned = 0;

        $instances = Deployment::query()
            ->whereHas('sitePreview')
            ->distinct()
            ->pluck('service_instance_id');

        foreach ($instances as $instanceId) {
            $old = SitePreview::query()
                ->whereHas('deployment', static fn (Builder $query) => $query->where('service_instance_id', $instanceId))
                ->orderByDesc('deployment_id')
                ->skip(self::KEEP_PER_SERVICE)
                ->take(1000)
                ->with('deployment:id,public_id')
                ->get();

            foreach ($old as $preview) {
                $this->store->deleteFor($preview->deployment->public_id);
                $preview->delete();
                $pruned++;
            }
        }

        $directories = $this->store->directories();
        /** @var list<string> $kept */
        $kept = Deployment::query()->whereIn('public_id', $directories)->whereHas('sitePreview')->pluck('public_id')->all();

        foreach (array_diff($directories, $kept) as $orphan) {
            $this->store->deleteFor($orphan);
        }

        return $pruned;
    }
}
