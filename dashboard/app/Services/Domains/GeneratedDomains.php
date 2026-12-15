<?php

declare(strict_types=1);

namespace App\Services\Domains;

use App\Enums\ServerRole;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Support\GeneratedHostname;
use App\Support\Hostname;
use App\Support\Servers\PublicEdges;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Picks the generated hostname of a web service in an environment
 * (docs/05 §5): `*.localhost` in local dev, the platform wildcard when one is
 * configured (instance settings `apps_domain`), else sslip.io on the team's
 * first edge server's public IPv4. Null when none of these is available.
 */
final class GeneratedDomains
{
    public function hostnameFor(Service $service, Environment $environment, Project $project): ?string
    {
        $hostname = $this->candidate($service->slug, $environment->slug, $project);

        if ($hostname === null || ! Hostname::isValid($hostname)) {
            return null;
        }

        // Hostnames are unique per install. Another team's project with the
        // same slug already gets its own label (ownLabel); this is the last
        // guard for an exact clash.
        if (Domain::query()->where('hostname', $hostname)->exists()) {
            $hostname = $this->candidate($service->slug, $environment->slug, $project, substr(strtolower(substr($project->public_id, 4)), -6));
        }

        return $hostname !== null && Hostname::isValid($hostname) ? $hostname : null;
    }

    /**
     * A generated hostname whose first label is `<svc>-<qualifier>` instead
     * of `<svc>-<env>`: immutable per-deployment URLs (`web-01jb7z6x`) and
     * preview branch aliases (`web-git-feature-login`), docs/05 §5. Not
     * checked against existing domains (callers own uniqueness).
     */
    public function hostnameWith(Service $service, string $qualifier, Project $project): ?string
    {
        $hostname = $this->candidate($service->slug, $qualifier, $project);

        return $hostname !== null && Hostname::isValid($hostname) ? $hostname : null;
    }

    private function candidate(string $service, string $environment, Project $project, string $suffix = ''): ?string
    {
        $projectLabel = $suffix === '' ? $project->slug : Hostname::label($project->slug, $suffix);

        if (config()->boolean('launchroom.domains.localhost')) {
            return GeneratedHostname::localhost($service, $environment, $this->ownLabel($project, $projectLabel, 'localhost'));
        }

        $appsDomain = InstanceSettings::current()->apps_domain;

        if (is_string($appsDomain) && $appsDomain !== '') {
            return GeneratedHostname::wildcard($service, $environment, $this->ownLabel($project, $projectLabel, strtolower($appsDomain)), $appsDomain);
        }

        // An edge the internet reaches comes first (D151): a home server
        // behind NAT only names the address when it is the only edge.
        $ip = PublicEdges::prefer(Server::query()
            ->where('team_id', $project->team_id)
            ->online()
            ->withRole(ServerRole::Edge)
            ->whereNotNull('public_ipv4')
            ->orderBy('id')
            ->get(['id', 'public_ipv4', 'behind_nat', 'public_reachable']))
            ->first()?->public_ipv4;

        return is_string($ip) ? GeneratedHostname::sslip($service, $environment, $projectLabel, $ip) : null;
    }

    /**
     * The project's label under a shared parent (`<label>.<apps domain>`):
     * project slugs are unique per team only, and every host under one
     * label is same-site (cookies scoped to `.<label>.<apps>` reach them
     * all). So a label belongs to one team: when another team's project
     * with the same slug came first, or another team already has hosts
     * under the label, this project gets the label with its id suffix
     * (`shop-k3j9q2`). The first team's hostnames keep the plain label.
     * sslip.io names carry the project inside the first label on the
     * team's own address, so they need none of this.
     */
    private function ownLabel(Project $project, string $label, string $base): string
    {
        $suffixed = Hostname::label($project->slug, substr(strtolower(substr($project->public_id, 4)), -6));

        if ($label === $suffixed) {
            return $label;
        }

        $parent = Hostname::label($label).'.'.$base;
        $taken = Project::query()
            ->where('slug', $project->slug)
            ->where('team_id', '!=', $project->team_id)
            ->when($project->exists, static fn ($query) => $query->where('id', '<', $project->id))
            ->exists()
            || Domain::query()
                ->where('team_id', '!=', $project->team_id)
                ->where(static fn (Builder $query) => $query->where('hostname', $parent)->orWhere('hostname', 'like', '%.'.$parent))
                ->exists();

        return $taken ? $suffixed : $label;
    }
}
