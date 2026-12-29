<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Actions\Alerts\ResolveAlert;
use App\Data\Security\FindingCheckData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Builds\ChosenBuilder;
use App\Enums\EnvironmentKind;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\FindingLevel;
use App\Enums\Security\InventorySource;
use App\Enums\Security\InventoryStatus;
use App\Enums\Security\SecurityFindingStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Enums\Security\Severity;
use App\Events\Broadcasts\SecurityChanged;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityPatch;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Support\Metrics\Cast;
use App\Support\Security\AutoFix;
use App\Support\Security\AutoFixFacts;
use App\Support\Security\FindingFacts;
use App\Support\Security\FindingRules;
use App\Support\Security\FixGroup;
use App\Support\Security\Impact;
use App\Support\Security\Lockfiles;
use App\Support\Security\VersionOrder;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes the findings of one team (docs/22 §5): every live deployment
 * of a non-preview environment whose image has a ready inventory, every
 * component whose OSV query matched advisories, one finding per (service
 * instance, advisory group, component version), its level and reasons from
 * FindingRules.
 *
 * Lifecycle (§5.5): new matches open a finding, a resolved one with the
 * same key reopens (a rollback), findings no longer matched resolve,
 * dismissed ones reopen when their level rises to "Action needed" or the
 * advisory becomes known exploited. Missing data never resolves anything:
 * withdrawn advisories and versions that left the live image do. An instance
 * whose new image isn't scanned yet keeps its findings until it is.
 *
 * Levels (D140): "Action needed" (`action_needed`), "Fixing automatically" when an
 * automatic security fix covers the finding (AutoFix: expected, or a
 * pending `security_patches` row), else "Other findings". Findings that
 * newly became "Action needed" (also when their automatic fix failed) are
 * investigated once automatically; the alert of their package (one per
 * thing to fix, D107) is raised when the investigation finishes (so the
 * notification carries its result), or right away when no investigation
 * can run. A failed automatic fix notifies once per package. Alerts of
 * packages without an open "Action needed" finding or a failed fix resolve.
 * Idempotent; one team at a time under an advisory lock. Each batch commits
 * on its own: a finding references its deployment, so a transaction over all
 * of them kept deployments waiting for minutes on a small server (D189).
 */
final readonly class EvaluateSecurityFindings
{
    /** Minutes an automatic investigation may hold back a finding's alert. */
    public const int ALERT_WAIT_MINUTES = 10;

    /** Findings, advisories and rows handled at a time (memory stays bounded). */
    public const int BATCH = 500;

    /** Columns every finding of an instance shares, updated together. */
    private const array TOUCHED = ['deployment_id', 'inventory_id', 'last_seen_at'];

    public function __construct(
        private StartInvestigation $investigate,
        private RaiseVulnerabilityAlert $alert,
        private RaiseFailedFixAlert $failedFix,
        private ResolveAlert $resolve,
    ) {}

    /**
     * @return array{open: int, actionNeeded: int, resolved: int}
     */
    public function handle(Team|int $team): array
    {
        $teamId = $team instanceof Team ? $team->id : $team;
        $now = CarbonImmutable::now();

        $lock = "security-evaluate|{$teamId}";
        DB::select('SELECT pg_advisory_lock(hashtext(?))', [$lock]);

        try {
            [$counts, $escalated] = $this->evaluate($teamId, $now);
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$lock]);
        }

        $this->afterEvaluation($teamId, $escalated, $now);

        $publicId = $team instanceof Team ? $team->public_id : Team::query()->whereKey($teamId)->value('public_id');

        if (is_string($publicId)) {
            broadcast(new SecurityChanged($publicId));
        }

        return $counts;
    }

    /**
     * Streams the team inventory by inventory, component by component, and
     * the findings of each service instance in batches of BATCH, so memory
     * stays bounded by one image's matches, not by the team's findings.
     *
     * @return array{array{open: int, actionNeeded: int, resolved: int}, list<int>}
     */
    private function evaluate(int $teamId, CarbonImmutable $now): array
    {
        $instances = $this->liveInstances($teamId);
        $byInventory = [];

        foreach ($instances as $instanceId => $instance) {
            $byInventory[$instance['inventory_id']][] = $instanceId;
        }

        $escalated = [];
        $resolved = 0;

        foreach ($byInventory as $inventoryId => $instanceIds) {
            $components = $this->matches($inventoryId);
            $domains = $this->publicDomains($instanceIds);
            $patches = $this->patches($instanceIds);
            /** @var array<int, array<int, true>> $seen ids of each instance's findings matched so far */
            $seen = array_fill_keys($instanceIds, []);
            /** @var array<int, list<array{component: array{ecosystem: string, name: string, version: string, kind: string, scope: string, presence: string, direct: bool, osv_ecosystem: string, osv_name: string, ids: list<string>}, key: string, group: array{ids: list<string>, severity: Severity, score: float|null, vector: string|null, fixed: list<string>, cves: list<string>, cwes: list<string>}, kev: array<string, string>}>> $pending */
            $pending = array_fill_keys($instanceIds, []);

            foreach ($components as $component) {
                $groups = $this->groups($component);
                $kev = $this->knownExploited($groups);

                foreach ($groups as $groupKey => $group) {
                    foreach ($instanceIds as $instanceId) {
                        $pending[$instanceId][] = ['component' => $component, 'key' => $groupKey, 'group' => $group, 'kev' => $kev];

                        if (count($pending[$instanceId]) >= self::BATCH) {
                            array_push($escalated, ...$this->flush($teamId, $instances[$instanceId], $pending[$instanceId], $seen[$instanceId], $domains[$instanceId] ?? null, $patches, $now));
                            $pending[$instanceId] = [];
                        }
                    }
                }

                unset($groups, $kev);
            }

            // Missing data changes nothing (docs/22 §4.4): a version still in
            // the live image whose OSV answer is missing or failed keeps its findings.
            $unchecked = $this->unchecked($inventoryId);

            foreach ($instanceIds as $instanceId) {
                array_push($escalated, ...$this->flush($teamId, $instances[$instanceId], $pending[$instanceId], $seen[$instanceId], $domains[$instanceId] ?? null, $patches, $now));
                $resolved += $this->resolveUnseen(
                    SecurityFinding::query()->where('team_id', $teamId)->where('service_instance_id', $instanceId),
                    $seen[$instanceId],
                    $unchecked,
                );
                unset($seen[$instanceId], $pending[$instanceId]);
            }
        }

        // Instances that are no longer live (removed, previews).
        $resolved += $this->resolveUnseen(
            SecurityFinding::query()->where('team_id', $teamId)->whereNotIn('service_instance_id', [...array_keys($instances), ...$this->unscannedInstances($teamId)]),
            [],
            [],
        );

        $open = SecurityFinding::query()->where('team_id', $teamId)->where('status', SecurityFindingStatus::Open->value);

        return [[
            'open' => (clone $open)->count(),
            'actionNeeded' => (clone $open)->where('level', FindingLevel::ActionNeeded->value)->count(),
            'resolved' => $resolved,
        ], $escalated];
    }

    /**
     * Upserts one batch of (component, advisory group) matches of one
     * instance against its open or dismissed findings, loaded (and locked)
     * for this batch only. Findings that only move to a new deployment or
     * scan are touched in one update.
     *
     * @param  array{instance: int, project: int, environment: int, deployment: int, inventory_id: int, built: bool, dockerfile: bool, security_updates: bool, environment_kind: string, lockfiles: list<array{path: string, kind: string}>}  $instance
     * @param  list<array{component: array{ecosystem: string, name: string, version: string, kind: string, scope: string, presence: string, direct: bool, osv_ecosystem: string, osv_name: string, ids: list<string>}, key: string, group: array{ids: list<string>, severity: Severity, score: float|null, vector: string|null, fixed: list<string>, cves: list<string>, cwes: list<string>}, kev: array<string, string>}>  $pending
     * @param  array<int, true>  $seen  ids of the instance's findings matched so far
     * @param  array<string, array{status: SecurityPatchStatus, started: CarbonImmutable, to: string}>  $patches
     * @return list<int> findings that newly became open "Action needed" findings
     */
    private function flush(int $teamId, array $instance, array $pending, array &$seen, ?string $domain, array $patches, CarbonImmutable $now): array
    {
        if ($pending === []) {
            return [];
        }

        return DB::transaction(function () use ($teamId, $instance, $pending, &$seen, $domain, $patches, $now): array {
            $existing = SecurityFinding::query()
                ->where('team_id', $teamId)
                ->where('service_instance_id', $instance['instance'])
                ->whereIn('status', [SecurityFindingStatus::Open->value, SecurityFindingStatus::Dismissed->value])
                ->whereIn('group_key', array_values(array_unique(array_column($pending, 'key'))))
                ->whereIn('name', array_values(array_unique(array_map(static fn (array $p): string => $p['component']['name'], $pending))))
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (SecurityFinding $f): string => self::key($f->service_instance_id, $f->group_key, $f->ecosystem, $f->name, $f->version));

            $escalated = [];
            $touched = [];

            foreach ($pending as $item) {
                $component = $item['component'];
                $key = self::key($instance['instance'], $item['key'], $component['ecosystem'], $component['name'], $component['version']);
                $patch = $patches[$instance['instance']."\0".$component['ecosystem']."\0".$component['name']."\0".$component['version']] ?? null;
                [$id, $escalates] = $this->upsert($teamId, $existing->get($key), $instance, $component, $item['key'], $item['group'], $item['kev'], $domain, $patch, $now, $touched);
                $seen[$id] = true;

                if ($escalates) {
                    $escalated[] = $id;
                }
            }

            foreach (array_chunk($touched, self::BATCH) as $ids) {
                SecurityFinding::query()->whereKey($ids)->update([
                    'deployment_id' => $instance['deployment'],
                    'inventory_id' => $instance['inventory_id'],
                    'last_seen_at' => $now,
                ]);
            }

            return $escalated;
        });
    }

    /**
     * Resolves the open or dismissed findings of the query that weren't
     * matched, except versions whose OSV answer is missing or failed.
     *
     * @param  EloquentBuilder<SecurityFinding>  $query
     * @param  array<int, true>  $seen
     * @param  array<string, true>  $unchecked  ecosystem\0name\0version
     */
    private function resolveUnseen(EloquentBuilder $query, array $seen, array $unchecked): int
    {
        $unseen = [];

        $query->whereIn('status', [SecurityFindingStatus::Open->value, SecurityFindingStatus::Dismissed->value])
            ->toBase()
            ->select(['id', 'ecosystem', 'name', 'version'])
            ->lazyById(self::BATCH * 2)
            ->each(static function (object $row) use ($seen, $unchecked, &$unseen): void {
                $id = Cast::id($row->id ?? null);

                if (! isset($seen[$id]) && ! isset($unchecked[Cast::string($row->ecosystem ?? null)."\0".Cast::string($row->name ?? null)."\0".Cast::string($row->version ?? null)])) {
                    $unseen[] = $id;
                }
            });

        $resolved = 0;

        foreach (array_chunk($unseen, self::BATCH) as $ids) {
            $resolved += DB::transaction(static function () use ($ids): int {
                $findings = SecurityFinding::query()->whereKey($ids)->whereIn('status', [SecurityFindingStatus::Open->value, SecurityFindingStatus::Dismissed->value])->lockForUpdate()->get();

                foreach ($findings as $finding) {
                    $finding->transitionTo(SecurityFindingStatus::Resolved);
                }

                return $findings->count();
            });
        }

        return $resolved;
    }

    /**
     * Creates, reopens or refreshes one finding. Returns its id and whether
     * it newly became an open "Action needed" finding; a finding that only moves to
     * a new deployment or scan (TOUCHED) isn't saved but added to `$touched`.
     *
     * @param  array{instance: int, project: int, environment: int, deployment: int, inventory_id: int, built: bool, dockerfile: bool, security_updates: bool, environment_kind: string, lockfiles: list<array{path: string, kind: string}>}  $instance
     * @param  array{ecosystem: string, name: string, version: string, kind: string, scope: string, presence: string, direct: bool, osv_ecosystem: string, osv_name: string, ids: list<string>}  $component
     * @param  array{ids: list<string>, severity: Severity, score: float|null, vector: string|null, fixed: list<string>, cves: list<string>, cwes: list<string>}  $group
     * @param  array<string, string>  $kev  CVE → date added
     * @param  array{status: SecurityPatchStatus, started: CarbonImmutable, to: string}|null  $patch  the latest automatic fix of this version
     * @param  list<int>  $touched
     * @return array{int, bool}
     */
    private function upsert(int $teamId, ?SecurityFinding $finding, array $instance, array $component, string $groupKey, array $group, array $kev, ?string $domain, ?array $patch, CarbonImmutable $now, array &$touched): array
    {
        $kevDates = array_values(array_filter(array_map(static fn (string $cve): ?string => $kev[$cve] ?? null, $group['cves'])));
        sort($kevDates);
        $known = $kevDates !== [];
        $fixedVersion = VersionOrder::nextFixed($component['ecosystem'], $component['version'], $group['fixed'])
            ?? (count($group['fixed']) === 1 ? $group['fixed'][0] : null);

        $lockfile = Lockfiles::evidence($component['ecosystem'], $component['kind'], $instance['lockfiles']);
        $expectedSince = $finding?->auto_fix_since?->toImmutable() ?? $now;
        $autoFix = AutoFix::coverage(new AutoFixFacts(
            enabled: $instance['security_updates'],
            builtImage: $instance['built'],
            dockerfile: $instance['dockerfile'],
            ecosystem: $component['ecosystem'],
            name: $component['name'],
            scope: $component['scope'],
            version: $component['version'],
            fixedVersion: $fixedVersion,
            patch: $patch['status'] ?? null,
            patchStartedAt: $patch['started'] ?? null,
            patchTo: $patch['to'] ?? null,
            expectedSince: $expectedSince,
            now: $now,
        ));
        $verdict = FindingRules::evaluate(new FindingFacts(
            ecosystem: $component['ecosystem'],
            name: $component['name'],
            kind: $component['kind'],
            scope: $component['scope'],
            presence: $component['presence'],
            builtImage: $instance['built'],
            preview: $instance['environment_kind'] === EnvironmentKind::Preview->value,
            public: $domain !== null,
            severity: $group['severity'],
            cvssScore: $group['score'],
            fixed: $group['fixed'] !== [],
            attackVector: $group['vector'],
            knownExploited: $known,
            fixedVersion: $fixedVersion,
            domain: $domain,
            lockfile: $lockfile !== null ? basename($lockfile) : null,
            impact: Impact::classify($group['cwes']),
            autoFix: $autoFix,
        ));
        // The build side has EXPECT_MINUTES from the first time a fix was
        // expected; a gap (switch off, major update) starts a new window later.
        $waitingSince = match ($autoFix->state) {
            AutoFixState::Expected, AutoFixState::Stalled => $patch === null ? $expectedSince : $finding?->auto_fix_since,
            AutoFixState::None => null,
            default => $finding?->auto_fix_since,
        };

        $attributes = [
            'project_id' => $instance['project'],
            'environment_id' => $instance['environment'],
            'deployment_id' => $instance['deployment'],
            'inventory_id' => $instance['inventory_id'],
            'advisory_ids' => $group['ids'],
            'kind' => $component['kind'],
            'scope' => $component['scope'],
            'presence' => $component['presence'],
            'direct' => $component['direct'],
            'level' => $verdict->level,
            'reasons' => $verdict->reasonCodes(),
            'checks' => $verdict->checks,
            'attack_vector' => $group['vector'],
            'severity' => $group['severity'],
            'cvss_score' => $group['score'],
            'fixed_version' => $fixedVersion,
            'known_exploited' => $known,
            'known_exploited_since' => $kevDates[0] ?? null,
            'public' => $domain !== null,
            'last_seen_at' => $now,
            'auto_fix' => $autoFix->state,
            'auto_fix_since' => $waitingSince,
        ];

        if (! $finding instanceof SecurityFinding) {
            // A version that comes back (a rollback) reopens its old finding.
            $finding = SecurityFinding::query()
                ->where('service_instance_id', $instance['instance'])
                ->where('group_key', $groupKey)
                ->where('ecosystem', $component['ecosystem'])
                ->where('name', $component['name'])
                ->where('version', $component['version'])
                ->where('status', SecurityFindingStatus::Resolved->value)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($finding instanceof SecurityFinding) {
                $finding->fill([...$attributes, 'level_changed_at' => $now]);
                $finding->transitionTo(SecurityFindingStatus::Open);

                return [$finding->id, $verdict->level === FindingLevel::ActionNeeded];
            }

            $finding = SecurityFinding::query()->create([
                ...$attributes,
                'team_id' => $teamId,
                'service_instance_id' => $instance['instance'],
                'group_key' => $groupKey,
                'ecosystem' => $component['ecosystem'],
                'name' => $component['name'],
                'version' => $component['version'],
                'first_seen_at' => $now,
                'level_changed_at' => $now,
            ]);

            return [$finding->id, $verdict->level === FindingLevel::ActionNeeded];
        }

        if ($this->unchanged($finding, $attributes)) {
            $touched[] = $finding->id;

            return [$finding->id, false];
        }

        // "Other findings" or "Fixing automatically" that becomes "Action needed"
        // (an automatic fix failed) notifies again.
        $escalates = $finding->level !== FindingLevel::ActionNeeded && $verdict->level === FindingLevel::ActionNeeded;
        $rose = $finding->level === FindingLevel::WorthKnowing && $verdict->level === FindingLevel::ActionNeeded;
        $becameKnown = ! $finding->known_exploited && $known;

        $finding->fill([...$attributes, ...($finding->level !== $verdict->level ? ['level_changed_at' => $now] : [])]);

        // A dismissal holds until the finding gets more urgent (§5.5); a
        // failed automatic fix of a dismissed finding doesn't reopen it.
        if ($finding->status === SecurityFindingStatus::Dismissed && ($rose || ($becameKnown && $verdict->level === FindingLevel::ActionNeeded))) {
            $finding->forceFill(['level_changed_at' => $now, 'notified_at' => null]);
            $finding->transitionTo(SecurityFindingStatus::Open);

            return [$finding->id, true];
        }

        if ($escalates && $finding->status === SecurityFindingStatus::Open) {
            $finding->forceFill(['notified_at' => null]);
        }

        if (array_diff(array_keys($finding->getDirty()), self::TOUCHED) === []) {
            $touched[] = $finding->id;
            $finding->syncOriginal();
        } else {
            $finding->save();
        }

        return [$finding->id, $escalates && $finding->status === SecurityFindingStatus::Open];
    }

    /**
     * Whether only TOUCHED columns differ. Compares the stored values: the
     * model's own comparison casts each of them, 2 ms per finding on a small
     * server, and an image can have thousands. "Changed" is always safe to
     * answer, the model decides then.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function unchanged(SecurityFinding $finding, array $attributes): bool
    {
        foreach ($attributes as $column => $value) {
            if (in_array($column, self::TOUCHED, true)) {
                continue;
            }

            $stored = $finding->getRawOriginal($column);

            if ($value === null || $stored === null) {
                $same = $value === $stored;
            } elseif (is_array($value)) {
                $plain = array_map(static fn (mixed $item): mixed => $item instanceof FindingCheckData ? get_object_vars($item) : $item, $value);
                // `==` on the outside: jsonb keeps its own order of keys.
                $same = json_decode(Cast::string($stored), true) == $plain;
            } elseif ($value instanceof BackedEnum) {
                $same = $value->value === $stored;
            } elseif ($value instanceof DateTimeInterface) {
                $same = $value->getTimestamp() === CarbonImmutable::parse(Cast::string($stored))->getTimestamp();
            } elseif (is_float($value)) {
                $same = is_numeric($stored) && round($value, 1) === round((float) $stored, 1);
            } else {
                $same = $value === $stored;
            }

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    /**
     * Automatic investigations, alerts and resolutions after commit.
     *
     * @param  list<int>  $escalated
     */
    private function afterEvaluation(int $teamId, array $escalated, CarbonImmutable $now): void
    {
        // The escalated findings by instance (ids only) and one finding per package.
        $byInstance = [];

        foreach (array_chunk($escalated, self::BATCH) as $ids) {
            foreach (SecurityFinding::query()->whereKey($ids)->orderBy('id')->toBase()->get(['id', 'service_instance_id', 'ecosystem', 'name']) as $row) {
                $instanceId = Cast::id($row->service_instance_id ?? null);
                $byInstance[$instanceId]['ids'][] = Cast::id($row->id ?? null);
                $byInstance[$instanceId]['packages'][Cast::string($row->ecosystem ?? null)."\0".Cast::string($row->name ?? null)] ??= Cast::id($row->id ?? null);
            }
        }

        // One alert per package (docs/22 §10), however many of its findings are new.
        $packages = [];

        foreach ($byInstance as $instanceId => ['ids' => $ids, 'packages' => $leads]) {
            $instance = ServiceInstance::query()->where('team_id', $teamId)->whereKey($instanceId)->first();
            $first = SecurityFinding::query()->whereKey($ids[0])->first();

            if (! $instance instanceof ServiceInstance || ! $first instanceof SecurityFinding) {
                continue;
            }

            // Once, automatically, so the notification and the page carry results (§7.1).
            $investigation = $this->investigate->handle($instance, $first, null, automatic: true)?->refresh();

            if ($investigation !== null) {
                foreach (array_chunk($ids, self::BATCH) as $chunk) {
                    SecurityFinding::query()->whereKey($chunk)->whereNull('investigation_id')->update(['investigation_id' => $investigation->id]);
                }
            }

            if ($investigation === null || $investigation->status->isTerminal()) {
                $packages += $leads;
            }
        }

        unset($byInstance);

        // Findings whose investigation never finished in time still notify.
        SecurityFinding::query()
            ->where('team_id', $teamId)
            ->actionNeeded()
            ->whereNull('notified_at')
            ->where('level_changed_at', '<=', $now->subMinutes(self::ALERT_WAIT_MINUTES))
            ->toBase()
            ->select(['id', 'ecosystem', 'name'])
            ->lazyById(self::BATCH)
            ->each(static function (object $row) use (&$packages): void {
                $packages[Cast::string($row->ecosystem ?? null)."\0".Cast::string($row->name ?? null)] ??= Cast::id($row->id ?? null);
            });

        foreach ($packages as $findingId) {
            $finding = SecurityFinding::query()->whereKey($findingId)->first();

            if ($finding instanceof SecurityFinding) {
                $this->alert->handle($finding);
            }
        }

        // A failed automatic fix notifies once per package (D140, §10): in
        // the package's "Action needed" alert when it has one, else on its own.
        $failed = SecurityPatch::query()
            ->where('team_id', $teamId)
            ->where('status', SecurityPatchStatus::Failed->value)
            ->whereNull('notified_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy(static fn (SecurityPatch $p): string => $p->ecosystem."\0".$p->name);

        foreach ($failed as $patches) {
            $lead = $patches->firstOrFail();
            $this->failedFix->handle($patches->values(), SecurityFinding::query()
                ->where('team_id', $teamId)
                ->where('ecosystem', $lead->ecosystem)
                ->where('name', $lead->name)
                ->actionNeeded()
                ->exists());
        }

        // Packages that still need someone: "Action needed", or an open finding
        // whose automatic fix failed.
        $urgent = SecurityFinding::query()
            ->where('team_id', $teamId)
            ->where('status', SecurityFindingStatus::Open->value)
            ->where(static fn (EloquentBuilder $q) => $q->where('level', FindingLevel::ActionNeeded->value)->orWhere('auto_fix', AutoFixState::Failed->value))
            ->distinct()
            ->get(['ecosystem', 'name'])
            ->map(static fn (SecurityFinding $f): string => 'security:'.FixGroup::key($f->ecosystem, $f->name))
            ->all();

        // Alerts raised per service before D107 (`security:<instance>`) stay until their service has nothing urgent left.
        $legacy = DB::table('security_findings as f')
            ->join('service_instances as si', 'si.id', '=', 'f.service_instance_id')
            ->where('f.team_id', $teamId)
            ->where('f.status', SecurityFindingStatus::Open->value)
            ->where('f.level', FindingLevel::ActionNeeded->value)
            ->distinct()
            ->pluck('si.public_id')
            ->map(static fn (mixed $id): string => 'security:'.Cast::string($id))
            ->all();
        $urgent = [...$urgent, ...$legacy];

        $firing = DB::table('alerts')
            ->where('team_id', $teamId)
            ->where('rule', AlertRule::Vulnerability->value)
            ->where('status', 'firing')
            ->pluck('subject_key')
            ->all();

        foreach (array_diff(array_map(Cast::string(...), $firing), $urgent) as $subject) {
            $this->resolve->handle($teamId, AlertRule::Vulnerability, $subject, 'No service needs this update anymore.');
        }
    }

    /**
     * Live, non-preview service instances whose image has a ready inventory.
     *
     * @return array<int, array{instance: int, project: int, environment: int, deployment: int, inventory_id: int, built: bool, dockerfile: bool, security_updates: bool, environment_kind: string, lockfiles: list<array{path: string, kind: string}>}>
     */
    private function liveInstances(int $teamId): array
    {
        $rows = DB::table('service_instances as si')
            ->join('environments as e', 'e.id', '=', 'si.environment_id')
            ->join('deployments as d', 'd.id', '=', 'si.active_deployment_id')
            ->join('image_inventories as i', 'i.id', '=', 'd.inventory_id')
            ->where('si.team_id', $teamId)
            ->whereNull('si.removed_at')
            ->where('e.kind', '!=', EnvironmentKind::Preview->value)
            ->where('i.status', 'ready')
            ->where('i.team_id', $teamId)
            ->get(['si.id', 'si.security_updates', 'e.project_id', 'e.id as environment_id', 'e.kind', 'd.id as deployment_id', DB::raw("d.plan->'summary'->>'builder' as builder"), 'i.id as inventory_id', 'i.source', 'i.lockfiles']);

        $out = [];

        foreach ($rows as $row) {
            $lockfiles = json_decode(Cast::string($row->lockfiles ?? null), true);
            $out[Cast::id($row->id ?? null)] = [
                'instance' => Cast::id($row->id ?? null),
                'project' => Cast::id($row->project_id ?? null),
                'environment' => Cast::id($row->environment_id ?? null),
                'deployment' => Cast::id($row->deployment_id ?? null),
                'inventory_id' => Cast::id($row->inventory_id ?? null),
                'built' => ($row->source ?? null) === InventorySource::Built->value,
                'dockerfile' => ($row->builder ?? null) === ChosenBuilder::Dockerfile->value,
                'security_updates' => (bool) ($row->security_updates ?? true),
                'environment_kind' => Cast::string($row->kind ?? null),
                'lockfiles' => is_array($lockfiles) ? array_values(array_filter($lockfiles, static fn (mixed $l): bool => is_array($l) && is_string($l['path'] ?? null) && is_string($l['kind'] ?? null))) : [],
            ];
        }

        return $out;
    }

    /**
     * Live, non-preview service instances whose image has no ready inventory
     * yet: a deployment goes live before its image is scanned.
     *
     * @return list<int>
     */
    private function unscannedInstances(int $teamId): array
    {
        return array_values(DB::table('service_instances as si')
            ->join('environments as e', 'e.id', '=', 'si.environment_id')
            ->join('deployments as d', 'd.id', '=', 'si.active_deployment_id')
            ->leftJoin('image_inventories as i', 'i.id', '=', 'd.inventory_id')
            ->where('si.team_id', $teamId)
            ->whereNull('si.removed_at')
            ->where('e.kind', '!=', EnvironmentKind::Preview->value)
            ->where(static fn (Builder $q) => $q->whereNull('i.id')->orWhere('i.status', '!=', InventoryStatus::Ready->value))
            ->pluck('si.id')
            ->map(Cast::id(...))
            ->all());
    }

    /**
     * The inventory's components with matched advisory ids.
     *
     * @return list<array{ecosystem: string, name: string, version: string, kind: string, scope: string, presence: string, direct: bool, osv_ecosystem: string, osv_name: string, ids: list<string>}>
     */
    private function matches(int $inventoryId): array
    {
        $rows = DB::table('inventory_components as c')
            ->join('advisory_queries as q', static function (JoinClause $join): void {
                $join->on('q.osv_ecosystem', '=', 'c.osv_ecosystem')->on('q.osv_name', '=', 'c.osv_name')->on('q.version', '=', 'c.osv_version');
            })
            ->where('c.inventory_id', $inventoryId)
            ->whereRaw('jsonb_array_length(q.advisory_ids) > 0')
            ->orderBy('c.ecosystem')->orderBy('c.name')->orderBy('c.version')
            ->get(['c.ecosystem', 'c.name', 'c.version', 'c.kind', 'c.scope', 'c.presence', 'c.direct', 'c.osv_ecosystem', 'c.osv_name', 'q.advisory_ids']);

        $out = [];

        foreach ($rows as $row) {
            $ids = json_decode(Cast::string($row->advisory_ids ?? null), true);
            $out[] = [
                'ecosystem' => Cast::string($row->ecosystem ?? null),
                'name' => Cast::string($row->name ?? null),
                'version' => Cast::string($row->version ?? null),
                'kind' => Cast::string($row->kind ?? null),
                'scope' => Cast::string($row->scope ?? null),
                'presence' => Cast::string($row->presence ?? null),
                'direct' => (bool) ($row->direct ?? false),
                'osv_ecosystem' => Cast::string($row->osv_ecosystem ?? null),
                'osv_name' => Cast::string($row->osv_name ?? null),
                'ids' => is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [],
            ];
        }

        return $out;
    }

    /**
     * The inventory's versions whose OSV answer is missing or failed.
     *
     * @return array<string, true> ecosystem\0name\0version
     */
    private function unchecked(int $inventoryId): array
    {
        $rows = DB::table('inventory_components as c')
            ->leftJoin('advisory_queries as q', static function (JoinClause $join): void {
                $join->on('q.osv_ecosystem', '=', 'c.osv_ecosystem')->on('q.osv_name', '=', 'c.osv_name')->on('q.version', '=', 'c.osv_version');
            })
            ->where('c.inventory_id', $inventoryId)
            ->whereNotNull('c.osv_ecosystem')
            ->where(static fn (Builder $q) => $q->whereNull('q.checked_at')->orWhereNotNull('q.error'))
            ->get(['c.ecosystem', 'c.name', 'c.version']);

        $out = [];

        foreach ($rows as $row) {
            $out[Cast::string($row->ecosystem ?? null)."\0".Cast::string($row->name ?? null)."\0".Cast::string($row->version ?? null)] = true;
        }

        return $out;
    }

    /**
     * The component's matched advisories that aren't withdrawn, by group:
     * severity (GHSA label first, else CVSS v3), the highest score, the
     * vector of the most severe record, the fixed versions of the matched
     * package and CVEs. Advisories are read BATCH at a time and folded into
     * their group right away (a kernel package can match thousands).
     *
     * @param  array{ecosystem: string, name: string, version: string, osv_ecosystem: string, osv_name: string, ids: list<string>}  $component
     * @return array<string, array{ids: list<string>, severity: Severity, score: float|null, vector: string|null, fixed: list<string>, cves: list<string>, cwes: list<string>}>
     */
    private function groups(array $component): array
    {
        $groups = [];

        foreach (array_chunk(array_values(array_unique($component['ids'])), self::BATCH) as $chunk) {
            $rows = DB::table('advisories')->whereIn('id', $chunk)->whereNull('withdrawn')
                ->get(['id', 'group_key', 'severity_label', 'cvss', 'attack_vector', 'cve_ids', 'cwe_ids', 'affected'])
                ->keyBy('id');

            // In the component's order, so the ids of a group keep it.
            foreach ($chunk as $id) {
                $row = $rows->get($id);

                if (! is_object($row)) {
                    continue;
                }

                $cvss = json_decode(Cast::string($row->cvss ?? null), true);
                $cves = json_decode(Cast::string($row->cve_ids ?? null), true);
                $cwes = json_decode(Cast::string($row->cwe_ids ?? null), true);
                $affected = json_decode(Cast::string($row->affected ?? null), true);
                $label = is_string($row->severity_label ?? null) ? $row->severity_label : null;
                $score = is_array($cvss) && is_numeric($cvss['v3Score'] ?? null) ? (float) $cvss['v3Score'] : null;
                $vector = is_string($row->attack_vector ?? null) ? $row->attack_vector : null;
                $groupKey = Cast::string($row->group_key ?? null);

                $severity = Severity::fromLabel($label) ?? Severity::fromScore($score);
                $group = $groups[$groupKey] ?? ['ids' => [], 'severity' => Severity::Unknown, 'score' => null, 'vector' => null, 'fixed' => [], 'cves' => [], 'cwes' => [], 'rank' => -1];
                $group['ids'][] = $id;
                $group['cves'] = array_values(array_unique([...$group['cves'], ...(is_array($cves) ? array_filter($cves, is_string(...)) : [])]));
                $group['cwes'] = array_values(array_unique([...$group['cwes'], ...(is_array($cwes) ? array_filter($cwes, is_string(...)) : [])]));

                if ($severity->rank() > $group['rank'] || ($severity->rank() === $group['rank'] && ($score ?? 0) > ($group['score'] ?? 0))) {
                    $group['severity'] = $severity;
                    $group['rank'] = $severity->rank();
                    $group['vector'] = $vector;
                }

                if ($score !== null && ($group['score'] === null || $score > $group['score'])) {
                    $group['score'] = $score;
                }

                foreach (is_array($affected) ? $affected : [] as $entry) {
                    if (is_array($entry) && ($entry['ecosystem'] ?? null) === $component['osv_ecosystem'] && ($entry['name'] ?? null) === $component['osv_name'] && is_array($entry['fixed'] ?? null)) {
                        $group['fixed'] = array_values(array_unique([...$group['fixed'], ...array_values(array_filter($entry['fixed'], is_string(...)))]));
                    }
                }

                $groups[$groupKey] = $group;
            }

            unset($rows);
        }

        return array_map(static fn (array $group): array => [
            'ids' => $group['ids'],
            'severity' => $group['severity'],
            'score' => $group['score'],
            'vector' => $group['vector'],
            'fixed' => $group['fixed'],
            'cves' => $group['cves'],
            'cwes' => $group['cwes'],
        ], $groups);
    }

    /**
     * The latest automatic fix per (instance, ecosystem, name, from version)
     * of the given instances (D140, docs/22 §5.7).
     *
     * @param  list<int>  $instanceIds
     * @return array<string, array{status: SecurityPatchStatus, started: CarbonImmutable, to: string}>
     */
    private function patches(array $instanceIds): array
    {
        $out = [];

        $rows = DB::table('security_patches')
            ->whereIn('service_instance_id', $instanceIds)
            ->orderBy('service_instance_id')->orderBy('ecosystem')->orderBy('name')->orderBy('from_version')->orderByDesc('id')
            ->distinct(['service_instance_id', 'ecosystem', 'name', 'from_version'])
            ->select(['service_instance_id', 'ecosystem', 'name', 'from_version', 'to_version', 'status', 'started_at'])
            ->get();

        foreach ($rows as $row) {
            $status = SecurityPatchStatus::tryFrom(Cast::string($row->status ?? null));

            if ($status === null) {
                continue;
            }

            $out[Cast::id($row->service_instance_id ?? null)."\0".Cast::string($row->ecosystem ?? null)."\0".Cast::string($row->name ?? null)."\0".Cast::string($row->from_version ?? null)] = [
                'status' => $status,
                'started' => CarbonImmutable::parse(Cast::string($row->started_at ?? null)),
                'to' => Cast::string($row->to_version ?? null),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array{cves: list<string>}>  $groups
     * @return array<string, string> CVE → date added
     */
    private function knownExploited(array $groups): array
    {
        $cves = [];

        foreach ($groups as $group) {
            foreach ($group['cves'] as $cve) {
                $cves[$cve] = true;
            }
        }

        $out = [];

        foreach (array_chunk(array_keys($cves), self::BATCH) as $chunk) {
            foreach (DB::table('known_exploited')->whereIn('cve_id', $chunk)->get(['cve_id', 'date_added']) as $row) {
                $out[Cast::string($row->cve_id ?? null)] = substr(Cast::string($row->date_added ?? null), 0, 10);
            }
        }

        return $out;
    }

    /**
     * A public hostname per instance: generated and custom domains (custom
     * first). Previews aren't evaluated, so no route here is protected.
     *
     * @param  list<int>  $instanceIds
     * @return array<int, string>
     */
    private function publicDomains(array $instanceIds): array
    {
        $out = [];

        $rows = DB::table('domains')
            ->whereIn('service_instance_id', $instanceIds)
            ->whereIn('kind', ['custom', 'generated'])
            ->orderByRaw("CASE kind WHEN 'custom' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get(['service_instance_id', 'hostname']);

        foreach ($rows as $row) {
            $out[Cast::id($row->service_instance_id ?? null)] ??= Cast::string($row->hostname ?? null);
        }

        return $out;
    }

    private static function key(int $instance, string $group, string $ecosystem, string $name, string $version): string
    {
        return implode("\0", [$instance, $group, $ecosystem, $name, $version]);
    }
}
