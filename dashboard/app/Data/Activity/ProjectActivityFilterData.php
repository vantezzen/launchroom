<?php

declare(strict_types=1);

namespace App\Data\Activity;

use App\Data\Attributes\PublicIdOf;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

/**
 * The project activity page's filter: the groups that exist for one project,
 * a member, open alerts only, and how far back ("Load older").
 */
final class ProjectActivityFilterData extends Data
{
    public function __construct(
        #[In(['deploys', 'promotions', 'changes', 'alerts'])]
        public ?string $kind = null,
        #[PublicIdOf('mem')]
        public ?string $person = null,
        #[In(['open'])]
        public ?string $state = null,
        #[Between(ActivityFiltersData::PAGE, ActivityFiltersData::MAX)]
        public int $limit = ActivityFiltersData::PAGE,
    ) {}
}
