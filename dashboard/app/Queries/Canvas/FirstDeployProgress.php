<?php

declare(strict_types=1);

namespace App\Queries\Canvas;

use App\Data\Canvas\FirstDeployData;
use App\Data\Instance\FirstAppStepData;
use App\Enums\DeploymentStepName;
use App\Enums\ServiceKind;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\LogChunk;
use App\Models\ServiceInstance;
use Illuminate\Database\Eloquent\Collection;

/**
 * Progress of services deploying for the first time (U30): what their
 * canvas node shows instead of a bare "Building" for a minute. Also the
 * step list of the first-live card (App\Queries\FirstApp).
 */
final class FirstDeployProgress
{
    /** The steps shown, with their labels (Laravel Cloud style). */
    public const array STEPS = [
        DeploymentStepName::Build->value => 'Build',
        DeploymentStepName::Rollout->value => 'Start',
        DeploymentStepName::Health->value => 'Health check',
        DeploymentStepName::Route->value => 'Route',
    ];

    /** Longest log line a node shows (it truncates on screen anyway). */
    private const int LINE_LENGTH = 200;

    /** Newest log chunks searched for that line. */
    private const int CHUNKS = 5;

    /**
     * @param  Collection<int, ServiceInstance>  $instances
     * @param  array<int, Deployment>  $latest  instance id => latest deployment (ServiceStatusIndex::latestDeployments)
     * @return array<int, FirstDeployData> instance id => progress, only for instances that never went live and deploy now
     */
    public function for(Collection $instances, array $latest): array
    {
        $first = [];

        foreach ($instances as $instance) {
            $deployment = $latest[$instance->id] ?? null;

            if ($instance->active_deployment_id === null && $instance->removed_at === null && $deployment instanceof Deployment && $deployment->status->isUnfinished()) {
                $first[$instance->id] = $deployment;
            }
        }

        if ($first === []) {
            return [];
        }

        new Collection(array_values($first))->load('steps');
        $lines = $this->lastLines(array_values($first));
        $out = [];

        foreach ($first as $instanceId => $deployment) {
            $out[$instanceId] = new FirstDeployData(
                deploymentId: $deployment->public_id,
                steps: self::steps($deployment, $instances->firstWhere('id', $instanceId)?->service->kind),
                startedAt: $deployment->started_at ?? $deployment->queued_at,
                lastLine: $lines[$deployment->id] ?? null,
            );
        }

        return $out;
    }

    /**
     * The step rows of a deployment, pending where they haven't started.
     * Services that never build (images, databases) get no Build row unless
     * a build ran.
     *
     * @return list<FirstAppStepData>
     */
    public static function steps(Deployment $deployment, ?ServiceKind $kind): array
    {
        $byName = $deployment->steps->keyBy(static fn (DeploymentStep $step): string => $step->name->value);
        $steps = [];

        foreach (self::STEPS as $name => $label) {
            $step = $byName->get($name);

            if ($name === DeploymentStepName::Build->value && ! $step instanceof DeploymentStep && $kind !== ServiceKind::App) {
                continue;
            }

            $steps[] = new FirstAppStepData(
                label: $label,
                status: $step instanceof DeploymentStep ? $step->status->value : 'pending',
                startedAt: $step?->started_at,
                finishedAt: $step?->finished_at,
            );
        }

        return $steps;
    }

    public function lastLine(Deployment $deployment): ?string
    {
        return $this->lastLines([$deployment])[$deployment->id] ?? null;
    }

    /**
     * The newest non-empty line each deployment's tasks wrote (plan, build,
     * release command): where the wait goes. Only task chunks, which the
     * server running the task wrote (the trust rule of DeploymentLogs).
     *
     * @param  list<Deployment>  $deployments
     * @return array<int, string> deployment id => line
     */
    private function lastLines(array $deployments): array
    {
        $tasks = DaemonTask::query()
            ->whereIn('deployment_id', array_map(static fn (Deployment $deployment): int => $deployment->id, $deployments))
            ->get(['id', 'deployment_id', 'team_id']);
        $out = [];

        foreach ($tasks->groupBy('deployment_id') as $deploymentId => $own) {
            /** @var Collection<int, DaemonTask> $own */
            $chunks = LogChunk::query()
                ->where('team_id', $own->first()?->team_id)
                ->whereIn('daemon_task_id', $own->modelKeys())
                ->orderByDesc('id')
                ->limit(self::CHUNKS)
                ->get(['id', 'lines']);

            $line = self::lastText(array_merge(...$chunks->reverse()->map(static fn (LogChunk $chunk): array => $chunk->lines)->values()->all()));

            if ($line !== null) {
                $out[(int) $deploymentId] = $line;
            }
        }

        return $out;
    }

    /**
     * The last line that says something: without BuildKit's step number, and
     * past its bookkeeping ("#7 DONE 0.1s", "#5 CACHED", its own log lines)
     * and the notes of the version manager: a compiler that prints nothing
     * for minutes would keep "mise WARN deprecated" on screen.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function lastText(array $lines): ?string
    {
        foreach (array_reverse($lines) as $line) {
            $text = is_string($line['text'] ?? null) ? $line['text'] : '';
            // Colour and cursor codes, then whatever control characters remain.
            $text = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]|\e\][^\a]*\a/', '', $text);
            $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));

            $text = (string) preg_replace('/^#\d+(\s+|$)/', '', $text, 1, $step);

            if ($step > 0 && preg_match('/^(DONE \d|CACHED$|time="|mise (WARN|INFO)\b|No build cache yet)/', $text) === 1) {
                continue;
            }

            if ($text !== '') {
                return mb_strimwidth($text, 0, self::LINE_LENGTH, '…');
            }
        }

        return null;
    }
}
