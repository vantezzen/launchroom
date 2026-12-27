<?php

declare(strict_types=1);

namespace App\Queries\Sessions;

use App\Data\Services\DatabaseSource;
use App\Data\Sessions\ConsoleTabData;
use App\Data\Sessions\DataTabData;
use App\Data\Sessions\OpenSessionData;
use App\Data\Sessions\QueryHistoryItemData;
use App\Data\Sessions\RecoveryShellData;
use App\Data\Sessions\SessionHistoryItemData;
use App\Data\Sessions\SessionReplicaData;
use App\Enums\Crypto\ProjectCiphertext;
use App\Enums\DaemonFeature;
use App\Enums\Sessions\InteractiveSessionKind;
use App\Enums\Sessions\SessionEndReason;
use App\Enums\WorkloadPhase;
use App\Exceptions\DecryptionFailed;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Sessions\DatabaseQuery;
use App\Models\Sessions\InteractiveSession;
use App\Models\User;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Sessions\SessionFailures;
use App\Services\Sessions\SessionRelay;
use App\Services\Sessions\SessionTargets;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Read models of the Console and Data tabs (docs/08 §15), with the
 * Console tab's recovery shell (OD9).
 */
final readonly class SessionTabs
{
    private const int RECENT = 10;

    public function __construct(
        private SessionTargets $targets,
        private SessionRelay $relay,
        private ProjectKeyring $keyring,
    ) {}

    public function console(ServiceInstance $instance, User $user): ConsoleTabData
    {
        $replicas = $this->targets->replicas($instance, InteractiveSessionKind::Console);
        $instance->loadMissing('environment.project.team');

        return new ConsoleTabData(
            available: $this->relay->available() && $replicas->isNotEmpty(),
            unavailableReason: $this->unavailable($replicas->isNotEmpty(), 'No replica of this service is running on a server that allows consoles. Deploy it, or check the server’s LR_INTERACTIVE_SESSIONS setting.'),
            replicas: array_values($replicas->map(static fn (Placement $placement): SessionReplicaData => SessionReplicaData::fromPlacement($placement))->all()),
            shells: ['', ...OpenSessionData::SHELLS],
            record: $instance->environment->project->team->settings->recordConsoleSessions,
            idleMinutes: config()->integer('launchroom.sessions.idle_minutes'),
            maxMinutes: config()->integer('launchroom.sessions.max_minutes'),
            sessions: $this->recent($instance, $user, InteractiveSessionKind::Console),
            recovery: $this->recovery($instance, $user),
        );
    }

    /**
     * The recovery shell (OD9): only while a replica's container won't stay
     * up, or while someone's recovery session is still listed.
     */
    public function recovery(ServiceInstance $instance, User $user): ?RecoveryShellData
    {
        $stuck = $this->targets->stuckReplicas($instance);
        $sessions = $this->recent($instance, $user, InteractiveSessionKind::Recovery);

        if ($stuck->isEmpty() && $sessions === []) {
            return null;
        }

        $allowed = $stuck->filter(static fn (Placement $placement): bool => $placement->server->supportsDaemonFeature(InteractiveSessionKind::Recovery->feature()))->values();
        $outdated = $stuck->first();
        $instance->loadMissing('service');
        $hasData = $instance->service->kind->isStateful() || $instance->mountedVolumes()->isNotEmpty();

        return new RecoveryShellData(
            available: $this->relay->available() && $allowed->isNotEmpty(),
            unavailableReason: $this->unavailable($stuck->isNotEmpty(), 'Every replica of this service is running. Open a console instead.')
                ?? ($allowed->isEmpty() && $outdated instanceof Placement
                    ? "{$outdated->server->name} can’t open recovery shells yet. Update it in Settings → Updates, and check that its LR_INTERACTIVE_SESSIONS setting is on."
                    : null),
            replicas: array_values($allowed->map(static fn (Placement $placement): SessionReplicaData => SessionReplicaData::fromPlacement($placement))->all()),
            changesNeedStop: $hasData && $allowed->contains(static fn (Placement $placement): bool => in_array($placement->phase, WorkloadPhase::running(), true)),
            sessions: $sessions,
        );
    }

    public function data(ServiceInstance $instance, User $user): ?DataTabData
    {
        $source = $this->targets->database($instance);
        $dialect = $source?->engine->dataDialect();

        if (! $source instanceof DatabaseSource || $dialect === null) {
            return null;
        }

        $placement = DatabaseWorkloads::servingPlacement($instance);
        $running = $placement instanceof Placement && $this->targets->replica($instance, $placement->workload_id, InteractiveSessionKind::Data) instanceof Placement;
        $feature = $source->engine->daemonFeature();
        $outdated = $running && $feature instanceof DaemonFeature && ! $placement->server->supportsDaemonFeature($feature)
            ? "Update {$placement->server->name} in Settings → Updates to browse {$source->engine->label()}."
            : null;

        return new DataTabData(
            available: $this->relay->available() && $running && $outdated === null,
            unavailableReason: $this->unavailable($running, $source->engine->label().' isn’t running right now. Deploy it to browse its data.')
                ?? $outdated,
            engine: $source->engine->value,
            engineLabel: $source->engine->label(),
            dialect: $dialect,
            replica: $running ? SessionReplicaData::fromPlacement($placement) : null,
            idleMinutes: config()->integer('launchroom.sessions.idle_minutes'),
            history: $this->history($instance, $user),
            countsLater: $running && $placement->server->supportsDaemonFeature(DaemonFeature::SchemaCounts),
        );
    }

    /**
     * @return list<SessionHistoryItemData>
     */
    public function recent(ServiceInstance $instance, User $user, InteractiveSessionKind $kind): array
    {
        return array_values(InteractiveSession::query()
            ->where('service_instance_id', $instance->id)
            ->where('kind', $kind->value)
            ->visibleTo($user, $instance->team_id)
            ->with(['user:id,name', 'server:id,name', 'daemonTask:id,error,result'])
            ->latest('id')
            ->limit(self::RECENT)
            ->get()
            ->map(static fn (InteractiveSession $session): SessionHistoryItemData => self::item($session, $user))
            ->all());
    }

    public static function item(InteractiveSession $session, User $user): SessionHistoryItemData
    {
        $from = $session->started_at ?? $session->created_at;

        return new SessionHistoryItemData(
            id: $session->public_id,
            kind: $session->kind,
            status: $session->status,
            userName: $session->user->name,
            isMine: $session->user_id === $user->id,
            replicaLabel: 'Replica '.($session->slot + 1),
            serverName: $session->server?->name,
            shell: $session->shell,
            openedAt: ($session->created_at ?? now())->toIso8601String(),
            endedAt: $session->ended_at?->toIso8601String(),
            durationSeconds: $session->ended_at !== null && $from !== null ? (int) abs($session->ended_at->diffInSeconds($from)) : null,
            endReason: $session->end_reason?->sentence(),
            exitCode: $session->exit_code,
            canEnd: $session->status->isLive() && Gate::forUser($user)->allows('end', $session),
            hasRecording: ! $session->status->isLive() && $session->record && Gate::forUser($user)->allows('viewRecording', $session),
            failure: in_array($session->end_reason, [SessionEndReason::Error, SessionEndReason::Refused, SessionEndReason::Exited], true)
                ? SessionFailures::sentence($session->daemonTask?->result?->session?->failure, $session->daemonTask?->error, $session->shell)
                : null,
        );
    }

    /**
     * @return list<QueryHistoryItemData>
     */
    public function history(ServiceInstance $instance, User $user): array
    {
        $instance->loadMissing('environment.project');
        $project = $instance->environment->project;

        return array_values(DatabaseQuery::query()
            ->where('service_instance_id', $instance->id)
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(config()->integer('launchroom.sessions.history_limit'))
            ->get()
            ->map(function (DatabaseQuery $query) use ($project): QueryHistoryItemData {
                try {
                    $statement = $this->keyring->decrypt(ProjectCiphertext::Query, $project, $query->public_id, $query->statement);
                } catch (DecryptionFailed|LogicException) {
                    // History pruned with its key before rotation covered SQL history stays unreadable.
                    $statement = null;
                }

                return new QueryHistoryItemData(
                    id: $query->public_id,
                    statement: $statement,
                    status: $query->status,
                    allowWrites: $query->allow_writes,
                    truncated: $query->truncated,
                    rows: $query->rows,
                    durationMs: $query->duration_ms,
                    createdAt: ($query->created_at ?? now())->toIso8601String(),
                );
            })
            ->all());
    }

    private function unavailable(bool $running, string $notRunning): ?string
    {
        return match (true) {
            config('launchroom.sessions.enabled') !== true => 'Live sessions are turned off on this launchroom.',
            ! $this->relay->available() => 'Live sessions need realtime updates (Reverb), which are off on this launchroom.',
            ! $running => $notRunning,
            default => null,
        };
    }
}
