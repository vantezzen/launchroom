<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\AnalyticsView;
use App\Enums\EnvironmentKind;
use App\Enums\RemoteAccess\RemoteAccessKind;
use App\Enums\TaskBackedAccessStatus;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Placement;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\ServiceInstance;
use App\Services\Databases\PasswordUse;
use App\Services\Databases\PasswordUsers;
use App\Support\Links;
use App\Support\Metrics\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A managed database runs out of connections (D180, docs/15 §3.4). Names
 * who connects: every replica opens a pool of its own, so replicas multiply
 * what one app is configured to use.
 */
final readonly class ConnectionsHigh extends AlertCondition
{
    /** From here on apps are refused any moment. */
    private const float CRITICAL_PERCENT = 95.0;

    private const int NAMED = 4;

    public function __construct(
        private PasswordUsers $users,
    ) {}

    public function rule(): AlertRule
    {
        return AlertRule::ConnectionsHigh;
    }

    public function resolvedReason(): string
    {
        return 'Enough connections are free again.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $rows = DB::table('workload_metric_samples as m')
            ->join('service_instances as si', 'si.id', '=', 'm.service_instance_id')
            ->join('environments as e', 'e.id', '=', 'si.environment_id')
            ->where('m.resolution', 1)
            ->where('m.at', '>=', $now->subMinutes(self::WINDOW_MINUTES)->toIso8601String())
            ->whereNotNull('m.connections')
            ->whereNull('si.removed_at')
            ->where('e.kind', '!=', EnvironmentKind::Preview->value)
            ->orderBy('m.at')
            ->get(['m.service_instance_id', 'si.team_id', 'm.at', 'm.connections', 'm.max_connections']);

        /** @var array<int, array{team: int, percent: list<float>, used: int, limit: int}> $databases */
        $databases = [];

        foreach ($rows as $row) {
            $team = Cast::id($row->team_id ?? null);
            $rule = $rules[$team][AlertRule::ConnectionsHigh->value] ?? null;
            $limit = Cast::id($row->max_connections ?? null);

            if ($rule === null || $limit < 1 || CarbonImmutable::parse(Cast::string($row->at ?? null))->lessThan($now->subMinutes($rule->minutes()))) {
                continue;
            }

            $id = Cast::id($row->service_instance_id ?? null);
            $used = Cast::id($row->connections ?? null);
            $databases[$id] = ['team' => $team, 'percent' => [...($databases[$id]['percent'] ?? []), 100 * $used / $limit], 'used' => $used, 'limit' => $limit];
        }

        $out = [];
        $models = ServiceInstance::query()->whereKey(array_keys($databases))->with(['service', 'environment.project'])->get()->keyBy('id');

        foreach ($databases as $id => $database) {
            $rule = $rules[$database['team']][AlertRule::ConnectionsHigh->value];

            if (count($database['percent']) < (int) ceil($rule->minutes() * 0.6)) {
                continue;
            }

            $percent = array_sum($database['percent']) / count($database['percent']);
            $instance = $models->get($id);

            if (! $instance instanceof ServiceInstance) {
                continue;
            }

            $key = $database['team'].'|service:'.$instance->public_id;

            if ($percent < (isset($firing[$key]) ? $rule->thresholdValue() - 10 : $rule->thresholdValue())) {
                continue;
            }

            $out[$key] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($instance->team_id),
                rule: AlertRule::ConnectionsHigh,
                subject: 'service:'.$instance->public_id,
                title: "{$instance->service->name} is running out of connections in {$instance->environment->name}",
                summary: "It uses {$database['used']} of the {$database['limit']} connections it allows. At the limit, apps get an error instead of a connection. ".$this->suggestion($instance, $database['used']),
                severity: $percent >= self::CRITICAL_PERCENT ? AlertSeverity::Critical : AlertSeverity::Warning,
                href: Links::analytics($instance->environment, $instance, '1h', AnalyticsView::Resources),
                project: $instance->environment->project,
                environment: $instance->environment,
                serviceInstance: $instance,
                facts: ['Connections' => "{$database['used']} of {$database['limit']}"],
                value: $percent,
            );
        }

        return $out;
    }

    private function suggestion(ServiceInstance $database, int $used): string
    {
        $accesses = RemoteAccess::query()->where('service_instance_id', $database->id)
            ->where('kind', RemoteAccessKind::Database->value)->where('status', TaskBackedAccessStatus::Open->value)
            ->where('active_connections', '>', 0)->pluck('active_connections');
        $uses = $this->users->restarts($database);

        // People's own connections (D182): the apps aren't the only cause.
        if ($accesses->isNotEmpty()) {
            $held = min($used, Cast::id($accesses->sum()));
            $people = "{$held} of them come from ".($accesses->count() === 1 ? 'a temporary access' : "{$accesses->count()} temporary accesses").', opened in the dashboard or by launchroom run.';

            return $uses === [] ? $people : $people.' '.$this->apps($uses);
        }

        return $this->apps($uses);
    }

    /**
     * @param  list<PasswordUse>  $uses
     */
    private function apps(array $uses): string
    {
        if ($uses === []) {
            return 'No service here refers to it, so look for clients outside its environment.';
        }

        $names = [];
        $replicated = false;

        foreach (array_slice($uses, 0, self::NAMED) as $use) {
            $replicas = $this->replicas($use);
            $replicated = $replicated || $replicas > 1;
            $names[] = $use->instance->service->name.($replicas > 1 ? " ({$replicas} replicas)" : '');
        }

        if (count($uses) > self::NAMED) {
            $names[] = (count($uses) - self::NAMED).' more';
        }

        $last = array_pop($names);
        $who = $names === [] ? "{$last} connects to it." : implode(', ', $names)." and {$last} connect to it.";

        return $who.' '.($replicated
            ? 'Every replica opens its own pool, so set a smaller pool size in the app or run fewer replicas.'
            : 'Set a smaller pool size in the app, and check that it closes connections it no longer needs.');
    }

    private function replicas(PasswordUse $use): int
    {
        return Placement::query()
            ->where('service_instance_id', $use->instance->id)
            ->where('deployment_id', $use->instance->active_deployment_id)
            ->where('role', WorkloadRole::Serving->value)
            ->whereIn('phase', WorkloadPhase::serving())
            ->count();
    }
}
