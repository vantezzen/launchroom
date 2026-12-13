<?php

declare(strict_types=1);

namespace App\Queries\Databases;

use App\Data\Databases\DatabaseUpgradeData;
use App\Data\Databases\DatabaseUpgradeRunData;
use App\Data\Databases\DatabaseUpgradeStepData;
use App\Data\Services\DatabaseSource;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\Transfers\CopyStepState;
use App\Models\Backups\BackupDestination;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseUpgrades;
use App\Services\Holds\Holds;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * What a database's Source settings show about major upgrades (D148,
 * docs/14 §15): the versions it can go to, the facts the review needs, and
 * the latest upgrade with its steps. Null for services that aren't a
 * database of an engine that upgrades.
 */
final readonly class DatabaseUpgradeView
{
    public function __construct(
        private DatabaseUpgrades $upgrades,
    ) {}

    public function for(ServiceInstance $instance, User $user): ?DatabaseUpgradeData
    {
        $instance->loadMissing(['service', 'environment']);
        $source = DatabaseWorkloads::source($instance);

        if (! $source instanceof DatabaseSource || ! DatabaseUpgrades::supports($source->engine)) {
            return null;
        }

        $latest = DatabaseUpgradeRun::query()->where('service_instance_id', $instance->id)->latest('id')->first();
        // A finished upgrade stays on the card for a day; one in its window until it ends.
        $shown = $latest instanceof DatabaseUpgradeRun && ($latest->status === DatabaseUpgradeStatus::Succeeded || ! $latest->status->isTerminal() || $latest->finished_at?->gt(now()->subDay()) === true || $latest->updated_at?->gt(now()->subDay()) === true) ? $latest : null;
        $bytes = $this->upgrades->sizeBytes($instance);
        $refusal = $this->upgrades->refusal($instance);

        /** @var list<string> $dependents */
        $dependents = ServiceInstance::query()->whereKey(Holds::dependentsOf($instance))->with('service')->get()
            ->map(static fn (ServiceInstance $dependent): string => $dependent->service->name)
            ->unique()->sort()->values()->all();

        return new DatabaseUpgradeData(
            engine: $source->engine->label(),
            current: $source->version,
            targets: $this->upgrades->targets($source),
            refusal: $refusal?->message,
            canManage: Gate::forUser($user)->allows('create', [DatabaseUpgradeRun::class, $instance]),
            slug: $instance->service->slug,
            serviceName: $instance->service->name,
            environmentName: $instance->environment->name,
            sizeBytes: $bytes,
            estimateSeconds: DatabaseUpgrades::estimatedStopSeconds($bytes),
            dependents: $dependents,
            backupDestination: BackupDestination::forService($instance) instanceof BackupDestination,
            flavour: $source->flavour?->label(),
            retentionDays: max(1, intdiv(config()->integer('launchroom.database_upgrades.retention_hours'), 24)),
            run: $shown instanceof DatabaseUpgradeRun ? $this->run($shown, $user) : null,
        );
    }

    private function run(DatabaseUpgradeRun $run, User $user): DatabaseUpgradeRunData
    {
        $manage = Gate::forUser($user)->allows('manage', $run);
        $result = $run->result ?? [];
        $warnings = is_array($result['warnings'] ?? null) ? array_values(array_filter($result['warnings'], is_string(...))) : [];
        $durationMs = $result['durationMs'] ?? null;

        return new DatabaseUpgradeRunData(
            id: $run->public_id,
            status: $run->status,
            from: "{$run->engine->label()} {$run->from_version}",
            to: "{$run->engine->label()} {$run->to_version}",
            steps: $this->steps($run),
            error: $run->error,
            tables: is_int($result['tables'] ?? null) ? $result['tables'] : null,
            rows: is_int($result['rows'] ?? null) ? $result['rows'] : null,
            databases: is_int($result['databases'] ?? null) ? $result['databases'] : null,
            durationSeconds: $run->holding_since !== null && $run->status !== DatabaseUpgradeStatus::Failed && $run->finished_at !== null
                ? (int) max(1, $run->holding_since->diffInSeconds($run->finished_at))
                : (is_int($durationMs) ? intdiv($durationMs, 1000) : null),
            warnings: $warnings,
            safetyNote: $run->safety_note,
            startedAt: $run->created_at === null ? null : CarbonImmutable::parse($run->created_at),
            finishedAt: $run->finished_at === null ? null : CarbonImmutable::parse($run->finished_at),
            retainUntil: $run->retain_until === null ? null : CarbonImmutable::parse($run->retain_until),
            canCancel: $manage && $run->status->cancellable(),
            canRollBack: $manage && $run->status === DatabaseUpgradeStatus::Succeeded && $run->retain_until?->isFuture() === true,
            canKeep: $manage && $run->status === DatabaseUpgradeStatus::Succeeded,
        );
    }

    /**
     * @return list<DatabaseUpgradeStepData>
     */
    private function steps(DatabaseUpgradeRun $run): array
    {
        $failed = $run->status === DatabaseUpgradeStatus::Failed;
        $cancelled = $run->status === DatabaseUpgradeStatus::Cancelled;
        $to = "{$run->engine->label()} {$run->to_version}";
        $done = [
            'backup' => $run->backed_up_at !== null,
            'start' => $run->target_ready_at !== null,
            'hold' => $run->copy_started_at !== null,
            'copy' => $run->copied_at !== null,
            'switch' => $run->switched_at !== null && $run->status !== DatabaseUpgradeStatus::Switching,
            'restart' => in_array($run->status, [DatabaseUpgradeStatus::Succeeded, DatabaseUpgradeStatus::Completed, DatabaseUpgradeStatus::RollingBack, DatabaseUpgradeStatus::RolledBack], true),
        ];
        $labels = [
            'backup' => 'Safety backup',
            'start' => "Start {$to}",
            'hold' => 'Stop apps',
            'copy' => 'Copy and check',
            'switch' => 'Switch',
            'restart' => 'Start apps',
        ];
        $steps = [];
        $current = null;

        foreach ($labels as $key => $label) {
            $state = match (true) {
                $done[$key] => CopyStepState::Done,
                $current !== null => CopyStepState::Waiting,
                $failed => CopyStepState::Failed,
                $cancelled => CopyStepState::Cancelled,
                default => CopyStepState::Current,
            };

            // Backup and start run side by side while preparing.
            if ($key === 'start' && $state === CopyStepState::Waiting && $run->status === DatabaseUpgradeStatus::Preparing && ! $done['start']) {
                $state = CopyStepState::Current;
            }

            if ($state !== CopyStepState::Done && $current === null) {
                $current = $key;
            }

            $detail = match (true) {
                $key === 'backup' && $run->safety_note !== null => 'Skipped: '.rtrim($run->safety_note, '.'),
                $key === 'copy' && $state === CopyStepState::Done && is_int($run->result['rows'] ?? null) => number_format($run->result['rows']).' rows, the same on both sides',
                default => null,
            };

            $steps[] = new DatabaseUpgradeStepData($key, $label, $key === 'backup' && $run->safety_note !== null ? CopyStepState::Skipped : $state, $detail);
        }

        return $steps;
    }
}
