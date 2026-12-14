<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * What the domains section's routing editor can offer (D127, D128): the
 * ports a domain may target, the services a path rule may send to, the
 * environment's protection and where to change it.
 */
final class RoutingOptionsData extends Data
{
    /**
     * @param  list<int>  $ports  declared and EXPOSEd ports, the main port first
     * @param  list<RoutingServiceData>  $services
     * @param  list<string>  $rateLimitUpdate  edges that can't apply rate limits yet (D147)
     * @param  list<string>  $botCheckUpdate  edges that can't show the bot check yet (D158)
     */
    public function __construct(
        public array $ports,
        public ?int $mainPort,
        public array $services,
        /** Null for previews: they follow the project's preview protection. */
        public ?EnvironmentProtectionData $protection,
        public ?string $protectionUrl,
        public RoutingLimitsData $limits = new RoutingLimitsData,
        public array $rateLimitUpdate = [],
        public array $botCheckUpdate = [],
    ) {}
}
