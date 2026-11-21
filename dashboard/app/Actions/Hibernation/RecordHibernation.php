<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Data\Hibernation\HibernationWakeData;
use App\Enums\Hibernation\HibernationEventKind;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationOutcome;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Hibernation\HibernationTrigger;
use App\Enums\Hibernation\StartSampleSource;
use App\Enums\LogSourceKind;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Events\LogChunksStored;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Hibernation\HibernationEvent;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Hibernation\WorkloadStartSample;
use App\Models\LogChunk;
use App\Models\Placement;
use App\Models\Previews\PreviewSettings;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Support\Hibernation\FreedMemory;
use App\Support\Hibernation\WakeDuration;
use App\Support\Logs\LogChunkRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies a report's hibernation part (docs/24 §12):
 *
 * - `Report.hibernation` replaces the server's groups (a full snapshot; an
 *   omitted list is none). A group whose state changed nudges the status of
 *   its members (D108).
 * - `Report.hibernationEvents` are stored once per (server, seq), each with
 *   a system line in its members' logs ("Woke on a request. Ready in
 *   0.4 s."); a wake of a service's group is a start sample (source wake).
 *
 * Keys resolve inside the server's team only; unknown keys are dropped.
 */
final readonly class RecordHibernation
{
    /**
     * @param  list<array<string, mixed>>|null  $groups  Report.hibernation (validated by App\Data\Protocol\V1\Report); null: a stale report, the snapshot is left as it is
     * @param  list<array<string, mixed>>  $events  Report.hibernationEvents
     */
    public function handle(Server $server, ?array $groups, array $events): void
    {
        if ($groups !== null) {
            $this->snapshot($server, $groups);
        }

        $this->events($server, $events);
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     */
    private function snapshot(Server $server, array $groups): void
    {
        $owners = $this->owners($server, array_map(static fn (array $group): string => self::str($group['key'] ?? null), $groups));
        $changed = [];

        DB::transaction(function () use ($server, $groups, $owners, &$changed): void {
            $existing = HibernationGroup::query()->where('server_id', $server->id)->lockForUpdate()->get()->keyBy('key');
            $seen = [];

            foreach ($groups as $group) {
                $key = self::str($group['key'] ?? null);
                $owner = $owners[$key] ?? null;

                if ($owner === null) {
                    continue;
                }

                $seen[$key] = true;
                $state = HibernationState::from(self::str($group['state'] ?? null));
                $row = $existing->get($key) ?? new HibernationGroup(['team_id' => $server->team_id, 'server_id' => $server->id, 'key' => $key]);

                if (! $row->exists || $row->state !== $state || $row->partial !== (($group['partial'] ?? false) === true)) {
                    $changed[] = $owner;
                }

                $row->fill([
                    'environment_id' => $owner['environment'],
                    'service_instance_id' => $owner['instance'],
                    'state' => $state,
                    'since' => CarbonImmutable::parse(self::str($group['since'] ?? null)),
                    'partial' => ($group['partial'] ?? false) === true,
                    'last_activity_at' => $this->time($group['lastActivityAt'] ?? null),
                    'hibernates_at' => $this->time($group['hibernatesAt'] ?? null),
                    'hold' => is_string($group['hold'] ?? null) ? HibernationHold::from($group['hold']) : null,
                    'freed_mb' => is_int($group['freedMb'] ?? null) ? $group['freedMb'] : 0,
                    'last_wake' => is_array($wake = $group['lastWake'] ?? null) ? new HibernationWakeData(
                        at: self::str($wake['at'] ?? null),
                        trigger: HibernationTrigger::from(self::str($wake['trigger'] ?? null)),
                        outcome: is_string($wake['outcome'] ?? null) ? HibernationOutcome::from($wake['outcome']) : null,
                        readyMs: $this->int($wake['readyMs'] ?? null),
                    ) : null,
                ])->save();
            }

            foreach ($existing as $key => $row) {
                if (! isset($seen[$key])) {
                    $changed[] = ['environment' => $row->environment_id, 'instance' => $row->service_instance_id];
                    $row->delete();
                }
            }
        });

        $this->nudge($changed);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     */
    private function events(Server $server, array $events): void
    {
        if ($events === []) {
            return;
        }

        $owners = $this->owners($server, array_map(static fn (array $event): string => self::str($event['group'] ?? null), $events));
        $logs = [];

        foreach ($events as $event) {
            $key = self::str($event['group'] ?? null);
            $owner = $owners[$key] ?? null;

            if ($owner === null) {
                continue;
            }

            $kind = HibernationEventKind::from(self::str($event['kind'] ?? null));
            $trigger = HibernationTrigger::from(self::str($event['trigger'] ?? null));
            $at = CarbonImmutable::parse(self::str($event['at'] ?? null));
            $seq = $this->int($event['seq'] ?? null) ?? 0;

            $inserted = HibernationEvent::query()->insertOrIgnore([
                'team_id' => $server->team_id,
                'server_id' => $server->id,
                'seq' => $seq,
                'key' => $key,
                'environment_id' => $owner['environment'],
                'service_instance_id' => $owner['instance'],
                'kind' => $kind->value,
                'trigger' => $trigger->value,
                'at' => $at,
                'duration_ms' => $this->int($event['durationMs'] ?? null),
                'freed_mb' => $this->int($event['freedMb'] ?? null),
                'need_mb' => $this->int($event['needMb'] ?? null),
                'available_mb' => $this->int($event['availableMb'] ?? null),
                'workload_id' => is_string($event['workload'] ?? null) ? $event['workload'] : null,
                'message' => is_string($event['message'] ?? null) ? mb_substr($event['message'], 0, 1024) : null,
            ]);

            if ($inserted === 0) {
                continue; // delivered before
            }

            $durationMs = $this->int($event['durationMs'] ?? null);

            if ($kind === HibernationEventKind::Woke && $owner['instance'] !== null && $durationMs !== null) {
                $this->sample($server, $owner['instance'], $at, $durationMs);
            }

            $logs[] = ['owner' => $owner, 'seq' => $seq, 'at' => $at, 'text' => $this->line($kind, $trigger, $event, $owner), 'level' => $kind === HibernationEventKind::WakeFailed || $kind === HibernationEventKind::WakeRefused ? 'warn' : 'info'];
        }

        $this->logLines($server, $logs);
    }

    /**
     * A wake's duration as a start-to-ready sample of the service it woke (docs/24 §3.4).
     */
    private function sample(Server $server, int $instanceId, CarbonImmutable $readyAt, int $durationMs): void
    {
        $workload = Placement::query()->where('server_id', $server->id)->where('service_instance_id', $instanceId)->orderBy('slot')->value('workload_id');

        if (! is_string($workload)) {
            return;
        }

        WorkloadStartSample::query()->insertOrIgnore([
            'service_instance_id' => $instanceId,
            'workload_id' => $workload,
            'started_at' => $readyAt->subMilliseconds($durationMs),
            'ready_ms' => $durationMs,
            'source' => StartSampleSource::Wake->value,
        ]);
        WorkloadStartSample::keepNewest($instanceId);
    }

    /**
     * "Hibernated after 30 minutes without requests. Freed about 180 MB.",
     * "Woke on a request. Ready in 0.4 s.", "Couldn't wake: needs about
     * 420 MB, 180 MB available." (docs/24 §12).
     *
     * @param  array<string, mixed>  $event
     * @param  array{environment: int, instance: int|null}  $owner
     */
    private function line(HibernationEventKind $kind, HibernationTrigger $trigger, array $event, array $owner): string
    {
        $freed = $this->int($event['freedMb'] ?? null);
        $duration = $this->int($event['durationMs'] ?? null);

        return match ($kind) {
            HibernationEventKind::Hibernated => ($trigger === HibernationTrigger::Idle
                ? 'Hibernated after '.$this->idleText($owner).' without requests.'
                : 'Hibernated with Hibernate now.').($freed !== null && $freed > 0 ? ' Freed '.FreedMemory::text($freed).'.' : ''),
            HibernationEventKind::Woke => 'Woke '.$trigger->wokeText().'.'.($duration !== null ? ' Ready in '.WakeDuration::text($duration).'.' : ''),
            HibernationEventKind::WakeRefused => 'Couldn’t wake: needs '.FreedMemory::text($this->int($event['needMb'] ?? null) ?? 0).', '.FreedMemory::amount($this->int($event['availableMb'] ?? null) ?? 0).' available.',
            HibernationEventKind::WakeFailed => 'Woke, but didn’t become ready in time.'.(is_string($event['message'] ?? null) && $event['message'] !== '' ? ' '.mb_substr($event['message'], 0, 300) : ''),
        };
    }

    /**
     * @param  array{environment: int, instance: int|null}  $owner
     */
    private function idleText(array $owner): string
    {
        if ($owner['instance'] !== null) {
            $minutes = ServiceInstance::query()->whereKey($owner['instance'])->value('hibernation_idle_minutes');
            $minutes = is_numeric($minutes) ? (int) $minutes : ServiceInstance::HIBERNATION_IDLE_MINUTES;
        } else {
            $project = Environment::query()->whereKey($owner['environment'])->value('project_id');
            $minutes = PreviewSettings::query()->where('project_id', $project)->value('hibernation_idle_minutes');
            $minutes = is_numeric($minutes) ? (int) $minutes : ServiceInstance::HIBERNATION_IDLE_MINUTES;
        }

        return WakeDuration::idle($minutes);
    }

    /**
     * One system line per event in the live deployment's log of every member.
     *
     * @param  list<array{owner: array{environment: int, instance: int|null}, seq: int, at: CarbonImmutable, text: string, level: string}>  $logs
     */
    private function logLines(Server $server, array $logs): void
    {
        if ($logs === []) {
            return;
        }

        $rows = [];
        $sources = [];

        foreach ($logs as $log) {
            $deployments = Deployment::query()
                ->whereIn('id', ServiceInstance::query()
                    ->select('active_deployment_id')
                    ->when($log['owner']['instance'] !== null, static fn ($query) => $query->whereKey($log['owner']['instance']))
                    ->where('environment_id', $log['owner']['environment'])
                    ->whereNotNull('active_deployment_id'))
                ->whereIn('id', Placement::query()->select('deployment_id')->where('server_id', $server->id))
                ->with(['environment', 'serviceInstance'])
                ->get();

            foreach ($deployments as $deployment) {
                $line = ['time' => $log['at']->toIso8601ZuluString('microsecond'), 'stream' => 'system', 'text' => $log['text'], 'step' => 'runtime', 'level' => $log['level']];
                $rows[] = LogChunkRow::build($server->team_id, $server->id, LogSourceKind::Deployment, $deployment->public_id, $log['seq'], [$line], false, LogChunkRow::scopeOf($deployment));
                $sources[$deployment->public_id] = ['kind' => LogSourceKind::Deployment, 'id' => $deployment->public_id];
            }
        }

        if ($rows === []) {
            return;
        }

        LogChunk::query()->insertOrIgnore($rows);
        event(new LogChunksStored($server->team_id, $server->id, array_values($sources)));
    }

    /**
     * The environment and service instance each key names, in the server's team.
     *
     * @param  list<string>  $keys
     * @return array<string, array{environment: int, instance: int|null}>
     */
    private function owners(Server $server, array $keys): array
    {
        $environments = array_values(array_unique(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'env_'))));
        $instances = array_values(array_unique(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'sin_'))));
        $owners = [];

        if ($environments !== []) {
            foreach (Environment::query()->where('team_id', $server->team_id)->whereIn('public_id', $environments)->get(['id', 'public_id']) as $environment) {
                $owners[$environment->public_id] = ['environment' => $environment->id, 'instance' => null];
            }
        }

        if ($instances !== []) {
            foreach (ServiceInstance::query()->where('team_id', $server->team_id)->whereIn('public_id', $instances)->get(['id', 'public_id', 'environment_id']) as $instance) {
                $owners[$instance->public_id] = ['environment' => $instance->environment_id, 'instance' => $instance->id];
            }
        }

        return $owners;
    }

    /**
     * @param  list<array{environment: int, instance: int|null}>  $owners
     */
    private function nudge(array $owners): void
    {
        if ($owners === []) {
            return;
        }

        $instances = [];
        $environments = [];

        foreach ($owners as $owner) {
            if ($owner['instance'] !== null) {
                $instances[] = $owner['instance'];
            } else {
                $environments[] = $owner['environment'];
            }
        }

        if ($environments !== []) {
            array_push($instances, ...ServiceInstance::query()->whereIn('environment_id', $environments)->whereNull('removed_at')->pluck('id')->all());
        }

        /** @var list<int> $instances */
        ServiceStatusChanged::forInstances($instances);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
