<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Data;

/**
 * Whether a deployment is served by the edge (D149, App\Services\Deployments\StaticRuntime):
 * the site id when it is, else null with the edges that keep it a container
 * because their launchroomd doesn't serve static sites yet (by name).
 */
final class StaticRuntimeData extends Data
{
    /**
     * @param  list<string>  $outdatedEdges
     */
    public function __construct(
        public ?string $site = null,
        public array $outdatedEdges = [],
    ) {}

    /**
     * The rollout step's note when outdated edges keep a static build in a container.
     */
    public function note(): ?string
    {
        if ($this->site !== null || $this->outdatedEdges === []) {
            return null;
        }

        $names = $this->outdatedEdges;
        $last = array_pop($names);
        $list = $names === [] ? $last : implode(', ', $names).' and '.$last;
        $verb = $names === [] ? 'runs' : 'run';

        return "Runs as a container because {$list} {$verb} an older launchroom. Update ".($names === [] ? 'it' : 'them').' to serve the site from the edge.';
    }
}
