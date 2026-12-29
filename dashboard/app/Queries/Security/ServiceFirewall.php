<?php

declare(strict_types=1);

namespace App\Queries\Security;

use App\Data\Security\BotCheckCountsData;
use App\Data\Security\ServiceFirewallData;
use App\Data\Security\WafExclusionData;
use App\Enums\Security\WafExclusionOrigin;
use App\Enums\Security\WafMode;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityInvestigation;
use App\Models\Security\WafExclusion;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Metrics\Cast;
use App\Support\Security\CrsRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The service panel's Web firewall page (docs/22 §9.6): the mode and
 * paranoia, the last 7 days for this service, its exceptions, edges that
 * can't protect it and its latest events, and what its domains' rate limits
 * answered (D147).
 */
final readonly class ServiceFirewall
{
    public function __construct(
        private WafOverview $waf,
    ) {}

    public function handle(ServiceInstance $instance, User $user): ServiceFirewallData
    {
        $instance->loadMissing(['service', 'environment.project']);
        $refs = new SecurityServiceRefs;
        $refs->load($instance->team_id, [$instance->id]);
        $ref = SecurityServiceRefs::ref($instance);
        $now = CarbonImmutable::now();
        $start = CarbonImmutable::createFromTimestampUTC(intdiv($now->getTimestamp(), 3600) * 3600 + 3600)->subDays(7);
        $series = array_fill(0, 168, 0);
        $blocked = 0;
        $detected = 0;

        foreach (DB::table('waf_samples')->where('service_instance_id', $instance->id)->where('resolution', 10)->where('at', '>=', $start->toIso8601String())->get(['at', 'blocked', 'detected']) as $row) {
            $i = intdiv(CarbonImmutable::parse(Cast::string($row->at ?? null))->getTimestamp() - $start->getTimestamp(), 3600);

            if ($i >= 0 && $i < 168) {
                $series[$i] += Cast::id($row->blocked ?? null) + Cast::id($row->detected ?? null);
            }

            $blocked += Cast::id($row->blocked ?? null);
            $detected += Cast::id($row->detected ?? null);
        }

        // Rate limits (D147) and bot protection (D158): from the
        // request metrics: 10-minute rollups for the week up to an hour ago,
        // minute rows since (the rollup runs every 10 minutes).
        $boundary = CarbonImmutable::createFromTimestampUTC(intdiv($now->getTimestamp() - 3600, 600) * 600)->toIso8601String();
        $rate = DB::table('request_metric_samples')
            ->where('service_instance_id', $instance->id)
            ->where(static fn (Builder $q): Builder => $q
                ->where(static fn (Builder $q): Builder => $q->where('resolution', 10)->where('at', '>=', $start->toIso8601String())->where('at', '<', $boundary))
                ->orWhere(static fn (Builder $q): Builder => $q->where('resolution', 1)->where('at', '>=', $boundary)))
            ->selectRaw('coalesce(sum(rate_limited), 0) as limited, coalesce(sum(rate_detected), 0) as detected, '.BotCheckCountsData::SUM_SQL)
            ->first();
        $gate = Gate::forUser($user);
        $networks = $gate->allows('viewClientNetworks', [SecurityFinding::class, $instance->team]);
        $watching = $this->waf->watching($instance->team_id, $refs, $instance->id);
        $edges = $instance->waf_mode === WafMode::Off ? [] : $this->waf->edges($instance->team_id);
        $ruleSet = null;

        foreach ($instance->team->servers()->whereNotNull('waf_status')->get() as $server) {
            $ruleSet ??= $server->waf_status?->ruleSet;
        }

        return new ServiceFirewallData(
            mode: $instance->waf_mode->value,
            paranoia: $instance->waf_paranoia,
            inspectBodyKiB: $instance->waf_inspect_body_kib,
            routed: $instance->domains()->whereIn('kind', ['custom', 'generated'])->exists(),
            canManage: $gate->allows('create', [WafExclusion::class, $instance]),
            blocked: $blocked,
            detected: $detected,
            series: array_values($series),
            watching: $watching[0] ?? null,
            exclusions: array_values(WafExclusion::query()->where('service_instance_id', $instance->id)->with('creator')->orderBy('id')->get()->map(static fn (WafExclusion $x): WafExclusionData => new WafExclusionData(
                $x->public_id,
                $x->rule_id,
                $x->rule_id === null ? 'Request content isn’t inspected' : CrsRules::message($x->rule_id),
                $x->path_prefix,
                $x->target,
                $x->note,
                $x->creator?->name,
                ($x->created_at ?? $now)->toIso8601ZuluString(),
                $x->origin === WafExclusionOrigin::Template,
            ))->values()->all()),
            edges: $edges,
            recent: $this->waf->events($instance->team_id, $refs, $networks, 10, $instance->id),
            ruleSet: $ruleSet,
            updateUrl: "{$ref->href}/firewall",
            exclusionsUrl: "{$ref->href}/firewall/exclusions",
            investigateUrl: "{$ref->href}/investigate",
            canInvestigate: $gate->allows('create', [SecurityInvestigation::class, $instance]),
            rateLimited: Cast::id($rate->limited ?? null),
            rateDetected: Cast::id($rate->detected ?? null),
            rateLimitedDomains: $instance->domains()->whereNotNull('rate_limit')->count(),
            botCheck: BotCheckCountsData::fromRow($rate, $instance->domains()->whereNotNull('bot_check')->count()),
        );
    }
}
