<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dns;

use App\Actions\Domains\ApplyDnsRecords;
use App\Data\Dns\DnsSetupInput;
use App\Enums\DnsProvider;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Dns\DnsConnection;
use App\Models\Domain;
use App\Models\Team;
use App\Models\User;
use App\Queries\Dns\TeamDomains;
use App\Services\Dns\DnsSetupPlanner;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Set up DNS (D156, docs/05 §5.1): `plan` reads the provider and returns the
 * diff, `apply` writes it after the one confirm. The current team's
 * connection must allow the user to use it, and every domain must be one
 * the user may change (DomainPolicy::update).
 */
final class DnsSetupController extends Controller
{
    public function plan(DnsSetupInput $input, #[CurrentTeam] Team $team, TeamDomains $teamDomains, DnsSetupPlanner $planner): JsonResponse
    {
        $connection = $this->connection($team);
        Gate::authorize('use', $connection);
        $domains = $this->editableDomains($team, $input, $teamDomains);

        return response()->json($planner->plan($connection, $domains, $input->proxied));
    }

    public function apply(Request $request, DnsSetupInput $input, #[CurrentTeam] Team $team, #[CurrentUser] User $user, TeamDomains $teamDomains, ApplyDnsRecords $apply): JsonResponse
    {
        $connection = $this->connection($team);
        Gate::authorize('use', $connection);
        $domains = $this->editableDomains($team, $input, $teamDomains);

        if ($input->fingerprint === null || $input->proxied === null) {
            throw DomainRuleViolation::on('fingerprint', 'Review the changes first.');
        }

        return response()->json($apply->handle($connection, $domains, $input->proxied, $input->fingerprint, $this->auditActor($request, $user)));
    }

    /**
     * The team's Cloudflare connection. Without one, a user who may connect
     * is told where to do it; anyone else is refused.
     */
    private function connection(Team $team): DnsConnection
    {
        $connection = $team->dnsConnections()->where('provider', DnsProvider::Cloudflare->value)->first();

        if (! $connection instanceof DnsConnection) {
            Gate::authorize('create', [DnsConnection::class, $team]);

            throw DomainRuleViolation::on('general', 'Connect Cloudflare in Settings → DNS first.');
        }

        return $connection;
    }

    /**
     * The named domains, looked up through the team, each one the user may change.
     *
     * @return Collection<int, Domain>
     */
    private function editableDomains(Team $team, DnsSetupInput $input, TeamDomains $teamDomains): Collection
    {
        $domains = $teamDomains->byIds($team, $input->domains);

        foreach ($domains as $domain) {
            Gate::authorize('update', $domain);
        }

        return $domains;
    }
}
