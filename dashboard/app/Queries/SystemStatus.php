<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Attention\AttentionItemData;
use App\Data\Systems\SystemStatusData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Alerts\AlertStatus;
use App\Enums\EnvironmentKind;
use App\Enums\StatusTone;
use App\Enums\Systems\SystemState;
use App\Models\Alerts\Alert;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The one answer to "is anything waiting for a person?" (D167, docs/08
 * §26), read by the systems badge and the System status view. Built from
 * the same sources as Needs attention and Activity, so the badge can't say ok
 * while either shows a problem:
 *
 * - Needs attention's rows (TeamAttention::all, however old) that are problems
 *   (failed, warning) or wait for someone's decision (a server or a fork
 *   pull request waiting for approval, auto-deploy paused after a
 *   rollback). Staged changes are the user's own work in progress and the
 *   replica hint and quiet app updates are suggestions: not counted.
 * - Every firing alert Activity counts (all but available updates) that no
 *   such row already covers, as a row of its own.
 */
final readonly class SystemStatus
{
    /** Rows kept for the view; the count is exact. */
    public const int MAX_ITEMS = 50;

    /** Kinds that wait for someone's decision without being a problem. */
    private const array DECISIONS = ['server', 'preview', 'paused'];

    public function __construct(
        private TeamAttention $attention,
        private ProjectSummaries $summaries,
    ) {}

    public function for(Team $team, User $user): SystemStatusData
    {
        $items = array_values(array_filter(
            $this->attention->all($team, $user, $this->summaries->for($team), suggestions: false),
            static fn (AttentionItemData $item): bool => $item->state->isProblem() || in_array($item->kind, self::DECISIONS, true),
        ));

        if (Gate::forUser($user)->allows('viewAny', [Alert::class, $team])) {
            array_push($items, ...$this->alerts($team, $items));
        }

        usort($items, static fn (AttentionItemData $a, AttentionItemData $b): int => [$b->state->rank(), $b->at?->getTimestamp() ?? 0] <=> [$a->state->rank(), $a->at?->getTimestamp() ?? 0]);
        $count = count($items);

        return new SystemStatusData(
            state: match (true) {
                $count > 0 => SystemState::NeedsYou,
                ! Server::query()->where('team_id', $team->id)->approved()->exists() => SystemState::Empty,
                default => SystemState::Ok,
            },
            count: $count,
            items: array_slice($items, 0, self::MAX_ITEMS),
        );
    }

    /**
     * Firing alerts no row covers: one row each, linking where the alert
     * does (else the open alerts in Activity).
     *
     * @param  list<AttentionItemData>  $items
     * @return list<AttentionItemData>
     */
    private function alerts(Team $team, array $items): array
    {
        $keys = array_map(static fn (AttentionItemData $item): string => $item->key, $items);
        $kinds = array_map(static fn (AttentionItemData $item): string => $item->kind, $items);
        $covers = static fn (string $needle): bool => array_any($keys, static fn (string $key): bool => str_contains($key, $needle));

        $alerts = Alert::query()
            ->where('team_id', $team->id)
            ->where('status', AlertStatus::Firing->value)
            ->where('rule', '!=', AlertRule::UpdateAvailable->value)
            ->with(['project:id,public_id,name', 'environment:id,public_id,name,kind,project_id', 'serviceInstance.service:id,public_id', 'server:id,public_id'])
            ->latest('opened_at')
            ->limit(self::MAX_ITEMS)
            ->get();

        $rows = [];

        foreach ($alerts as $alert) {
            $covered = match (true) {
                $alert->rule === AlertRule::Vulnerability => in_array('security', $kinds, true),
                $alert->rule === AlertRule::BackupFailed => in_array('backup', $kinds, true),
                $alert->serviceInstance !== null => $covers(':'.$alert->serviceInstance->service->public_id)
                    || ($alert->rule === AlertRule::DeployFailed && $alert->environment !== null && $covers('paused:'.$alert->environment->public_id)),
                $alert->server !== null => $covers(':'.$alert->server->public_id),
                default => false,
            };

            if ($covered) {
                continue;
            }

            $environment = $alert->environment;
            $rows[] = new AttentionItemData(
                key: "alert:{$alert->public_id}",
                kind: 'alert',
                state: $alert->severity === AlertSeverity::Critical ? StatusTone::Failed : StatusTone::Warning,
                title: $alert->title,
                context: match (true) {
                    $environment instanceof Environment && $alert->project !== null => $environment->kind === EnvironmentKind::Production ? $alert->project->name : "{$alert->project->name}, {$environment->name}",
                    default => $alert->project?->name,
                },
                detail: null,
                at: $alert->opened_at,
                href: $alert->href ?? route('activity.index', ['state' => 'open', 'kind' => 'alerts'], absolute: false),
                action: 'Open',
            );
        }

        return $rows;
    }
}
