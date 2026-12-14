<?php

declare(strict_types=1);

namespace App\Queries\Dns;

use App\Exceptions\DomainRuleViolation;
use App\Models\Domain;
use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * The team's domains a Set up DNS request names (D156), looked up through
 * the team, never by raw id (docs/09 R7). An id of another team, an unknown
 * id or a domain that isn't a custom one refuses the whole request.
 */
final readonly class TeamDomains
{
    /**
     * @param  list<string>  $ids  domain ids (`dom_…`)
     * @return Collection<int, Domain>
     *
     * @throws DomainRuleViolation
     */
    public function byIds(Team $team, array $ids): Collection
    {
        $domains = Domain::query()
            ->where('team_id', $team->id)
            ->whereIn('public_id', $ids)
            ->orderBy('hostname')
            ->get();

        if ($domains->count() !== count(array_unique($ids))) {
            throw DomainRuleViolation::on('domains', 'One of the domains isn’t in this team any more. Reload the page.');
        }

        return $domains;
    }
}
