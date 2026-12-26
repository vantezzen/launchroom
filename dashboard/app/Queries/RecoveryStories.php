<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\ControlPlaneHealthData;
use App\Data\Systems\RecoveryStoryData;
use App\Enums\DeploymentTrigger;
use App\Enums\EnvironmentKind;
use App\Enums\Recoveries\RecoveryKind;
use App\Enums\Recoveries\RecoveryStatus;
use App\Enums\Recoveries\RecoveryStoryKind;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Recoveries\Recovery;
use App\Models\Server;
use App\Models\Team;
use App\Support\Links;
use App\Support\Recoveries\RecoveryWords;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * What launchroom fixed by itself (D167, docs/08 §26), newest first, from
 * the facts their owners keep: restarts that brought a live container back
 * (`recoveries`, TrackRecoveries), automatic rollbacks (the rollback
 * deployment's `rollback_reason`, D89) and the watchdog's restarts of
 * launchroom's own services (the dashboard server's report, D90; only for
 * the team that owns that server). A restart counts once the container has
 * kept running for Recovery::SETTLE_SECONDS. Team-scoped by construction.
 */
final readonly class RecoveryStories
{
    /**
     * @return list<RecoveryStoryData>
     */
    public function for(Team $team, CarbonInterface $since, int $limit = 20): array
    {
        $stories = [...$this->restarts($team, $since, $limit), ...$this->rollbacks($team, $since, $limit), ...$this->watchdog($team, $since)];
        usort($stories, static fn (RecoveryStoryData $a, RecoveryStoryData $b): int => $b->at <=> $a->at);

        return array_slice($stories, 0, $limit);
    }

    /**
     * How many there were since then (the view's number).
     */
    public function count(Team $team, CarbonInterface $since): int
    {
        return $this->settled($team, $since)->count()
            + $this->rollbackQuery($team, $since)->count()
            + count($this->watchdog($team, $since));
    }

    /**
     * Restarts as Activity rows (TeamActivity), with their models.
     *
     * @param  list<int>  $environmentIds
     * @return list<Recovery>
     */
    public function restartsIn(int $teamId, array $environmentIds, int $limit): array
    {
        return array_values($this->settled($teamId, now()->subDays(Recovery::RETENTION_DAYS))
            ->whereIn('environment_id', $environmentIds)
            ->with(['serviceInstance.service:id,public_id,name'])
            ->latest('recovered_at')
            ->limit($limit)
            ->get()
            ->all());
    }

    /**
     * @return list<RecoveryStoryData>
     */
    private function restarts(Team $team, CarbonInterface $since, int $limit): array
    {
        return array_values($this->settled($team, $since)
            ->with(['serviceInstance.service:id,public_id,name', 'serviceInstance.environment.project:id,public_id,name', 'environment:id,public_id,name,kind,project_id'])
            ->latest('recovered_at')
            ->limit($limit)
            ->get()
            ->map(static fn (Recovery $recovery): RecoveryStoryData => new RecoveryStoryData(
                id: 'rcv_'.$recovery->id,
                kind: $recovery->kind === RecoveryKind::Unresponsive ? RecoveryStoryKind::Unresponsive : RecoveryStoryKind::Crashed,
                title: RecoveryWords::title($recovery->kind, $recovery->serviceInstance->service->name, $recovery->cause),
                outcome: RecoveryWords::outcome($recovery->backAfterSeconds()),
                context: self::where($recovery->environment, $recovery->serviceInstance->environment->project->name),
                at: $recovery->started_at,
                href: Links::service($recovery->serviceInstance, 'logs'),
            ))
            ->all());
    }

    /**
     * @return list<RecoveryStoryData>
     */
    private function rollbacks(Team $team, CarbonInterface $since, int $limit): array
    {
        return array_values($this->rollbackQuery($team, $since)
            ->with(['serviceInstance.service:id,name', 'environment:id,public_id,name,kind,project_id', 'environment.project:id,public_id,name'])
            ->latest('went_live_at')
            ->limit($limit)
            ->get()
            ->map(static function (Deployment $rollback): RecoveryStoryData {
                $live = $rollback->went_live_at;

                return new RecoveryStoryData(
                    id: 'rbk_'.$rollback->public_id,
                    kind: RecoveryStoryKind::RolledBack,
                    title: RecoveryWords::rollbackTitle($rollback->serviceInstance->service->name),
                    outcome: RecoveryWords::rollbackOutcome($live === null ? null : max(0, $live->getTimestamp() - $rollback->queued_at->getTimestamp())),
                    context: self::where($rollback->environment, $rollback->environment->project->name),
                    at: CarbonImmutable::instance($rollback->queued_at),
                    href: Links::deployment($rollback),
                );
            })
            ->all());
    }

    /**
     * The watchdog's restarts, for the team of the dashboard's server.
     *
     * @return list<RecoveryStoryData>
     */
    public function watchdog(Team|int $team, CarbonInterface $since): array
    {
        $server = Server::query()->where('team_id', $team instanceof Team ? $team->id : $team)->controlPlane()->first();
        $health = $server?->control_plane_health;

        if (! $health instanceof ControlPlaneHealthData) {
            return [];
        }

        $stories = [];

        foreach ($health->restarts as $restart) {
            $at = CarbonImmutable::parse($restart['at']);

            if ($at->lessThan($since)) {
                continue;
            }

            $stories[] = new RecoveryStoryData(
                id: 'wd_'.$restart['service'].'_'.$at->getTimestamp(),
                kind: RecoveryStoryKind::Watchdog,
                title: RecoveryWords::watchdogTitle($restart['service'], $restart['reason']),
                outcome: 'Restarted by launchroom.',
                context: null,
                at: $at,
                href: route('system.show', absolute: false),
            );
        }

        return $stories;
    }

    /**
     * @return Builder<Recovery>
     */
    private function settled(Team|int $team, CarbonInterface $since): Builder
    {
        return Recovery::query()
            ->where('team_id', $team instanceof Team ? $team->id : $team)
            ->where('status', RecoveryStatus::Recovered->value)
            ->where('started_at', '>=', $since)
            ->where('recovered_at', '<=', now()->subSeconds(Recovery::SETTLE_SECONDS));
    }

    /**
     * @return Builder<Deployment>
     */
    private function rollbackQuery(Team $team, CarbonInterface $since): Builder
    {
        return Deployment::query()
            ->where('deployments.team_id', $team->id)
            ->where('trigger', DeploymentTrigger::Rollback->value)
            ->whereNotNull('rollback_reason')
            ->where('queued_at', '>=', $since)
            ->wentLive();
    }

    private static function where(Environment $environment, string $project): string
    {
        return $environment->kind === EnvironmentKind::Production ? $project : "{$project}, {$environment->name}";
    }
}
