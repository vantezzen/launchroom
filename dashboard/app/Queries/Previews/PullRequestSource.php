<?php

declare(strict_types=1);

namespace App\Queries\Previews;

use App\Data\Services\GitSource;
use App\Enums\Git\GitProviderKind;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Where a project's pull requests come from (U31, docs/06 §5): previews
 * start from pull request events, which only connected GitHub, GitLab and
 * Gitea repositories send. A project built from a public URL (plain Git)
 * or only from images has none, and its Previews settings say so instead
 * of listing options that can't take effect.
 */
final class PullRequestSource
{
    /** The provider of the first service that builds from a connected repository; GitHub first. */
    public function for(Project $project): ?GitProviderKind
    {
        $providers = [];

        $services = Service::query()
            ->where('project_id', $project->id)
            ->whereRaw("source->>'type' = 'git'")
            ->whereHas('instances', static fn (Builder $instances) => $instances->whereNull('removed_at'))
            ->orderBy('id')
            ->get(['id', 'source']);

        foreach ($services as $service) {
            $source = $service->source;

            if ($source instanceof GitSource && $source->provider->hasApi() && $source->installationId !== null) {
                $providers[$source->provider->value] = $source->provider;
            }
        }

        return $providers[GitProviderKind::GitHub->value] ?? array_values($providers)[0] ?? null;
    }
}
