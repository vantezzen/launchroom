<?php

declare(strict_types=1);

namespace App\Data\Activity;

use App\Data\Attributes\PublicIdOf;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

/**
 * Activity filters: a project (team page), a member, a group of kinds and,
 * for alerts, `state=open` (only alerts still firing; Settings → Notifications
 * links here). `limit` grows by PAGE with each "Load older".
 */
final class ActivityFiltersData extends Data
{
    public const array GROUPS = [
        'deploys' => ['deploy', 'rollback', 'redeploy', 'update'],
        'promotions' => ['promotion', 'created'],
        'changes' => ['service', 'project', 'variable', 'domain', 'environment', 'copy'],
        'team' => ['server', 'member'],
        'alerts' => ['alert'],
        'recoveries' => ['recovery'],
    ];

    public const int PAGE = 50;

    public const int MAX = 500;

    public function __construct(
        #[PublicIdOf('prj')]
        public ?string $project = null,
        #[In(['deploys', 'promotions', 'changes', 'team', 'alerts', 'recoveries'])]
        public ?string $kind = null,
        #[PublicIdOf('mem')]
        public ?string $person = null,
        #[In(['open'])]
        public ?string $state = null,
        #[Between(self::PAGE, self::MAX)]
        public int $limit = self::PAGE,
    ) {}
}
