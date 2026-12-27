<?php

declare(strict_types=1);

namespace App\Queries\Security;

use App\Data\Security\AutomaticFixData;
use App\Data\Security\AutomaticFixesData;
use App\Data\Security\SecurityServiceRefData;
use App\Enums\Security\SecurityPatchStatus;
use App\Models\Security\SecurityPatch;
use App\Support\Links;
use App\Support\Metrics\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "Fixed automatically" on the Security page (D140, docs/22 §5.7, §9.2): the
 * latest automatic fix per (service instance, package, old version) that is
 * on its way, or went live or failed in the last 30 days. A failed one is
 * left out once its version is gone from the service (a later fix or
 * deploy took care of it). The vulnerability count is the advisories of
 * the old versions that went live fixed, from the findings they resolved.
 * Null when there is nothing to show.
 */
final readonly class AutomaticFixes
{
    public const int DAYS = 30;

    /**
     * @param  list<int>|null  $instances  narrow to these service instances
     */
    public function handle(int $teamId, SecurityServiceRefs $refs, ?array $instances = null): ?AutomaticFixesData
    {
        $since = CarbonImmutable::now()->subDays(self::DAYS);

        /** @var array<string, SecurityPatch> $latest */
        $latest = [];

        $patches = SecurityPatch::query()
            ->where('team_id', $teamId)
            ->when($instances !== null, static fn (Builder $q) => $q->whereIn('service_instance_id', $instances))
            ->where(static fn (Builder $q) => $q->where('status', SecurityPatchStatus::Pending->value)->orWhere('finished_at', '>=', $since))
            ->with('deployment')
            ->orderBy('id')
            ->get();

        foreach ($patches as $patch) {
            $latest[$this->key($patch->service_instance_id, $patch->ecosystem, $patch->name, $patch->from_version)] = $patch;
        }

        if ($latest === []) {
            return null;
        }

        $refs->load($teamId, array_values(array_unique(array_map(static fn (SecurityPatch $p): int => $p->service_instance_id, $latest))));
        [$advisories, $open] = $this->findings($teamId, $latest);

        $rows = [];
        $fixedAdvisories = [];
        $fixedServices = [];

        foreach ($latest as $key => $patch) {
            $service = $refs->get($patch->service_instance_id);

            // A failed fix whose version left the service needs nobody.
            if (! $service instanceof SecurityServiceRefData || ($patch->status === SecurityPatchStatus::Failed && ! isset($open[$key]))) {
                continue;
            }

            if ($patch->status === SecurityPatchStatus::Deployed) {
                $fixedServices[$patch->service_instance_id] = true;

                foreach ($advisories[$key] ?? [] as $group => $_) {
                    $fixedAdvisories[$group] = true;
                }
            }

            $rows[] = new AutomaticFixData(
                id: $patch->public_id,
                package: $patch->name,
                ecosystem: $patch->ecosystem,
                fromVersion: $patch->from_version,
                toVersion: $patch->to_version,
                status: $patch->status->value,
                service: $service,
                at: ($patch->finished_at ?? $patch->started_at)->toIso8601ZuluString(),
                deploymentHref: $patch->deployment !== null ? Links::deployment($patch->deployment) : null,
                lockfile: $patch->status === SecurityPatchStatus::Deployed ? $patch->lockfile : null,
                failure: $patch->status === SecurityPatchStatus::Failed ? $patch->failure : null,
                vulnerabilities: count($advisories[$key] ?? []),
            );
        }

        if ($rows === []) {
            return null;
        }

        $order = static fn (AutomaticFixData $f): int => match ($f->status) {
            'failed' => 0,
            'pending' => 1,
            default => 2,
        };
        usort($rows, static fn (AutomaticFixData $a, AutomaticFixData $b): int => [$order($a), $b->at, $a->package] <=> [$order($b), $a->at, $b->package]);

        return new AutomaticFixesData(
            vulnerabilities: count($fixedAdvisories),
            services: count($fixedServices),
            pending: count(array_filter($rows, static fn (AutomaticFixData $f): bool => $f->status === 'pending')),
            failed: count(array_filter($rows, static fn (AutomaticFixData $f): bool => $f->status === 'failed')),
            fixes: $rows,
        );
    }

    /**
     * Advisory groups per patch key (from its old version's findings, any
     * status but dismissed), and the keys that still have an open finding.
     *
     * @param  array<string, SecurityPatch>  $latest
     * @return array{array<string, array<string, true>>, array<string, true>}
     */
    private function findings(int $teamId, array $latest): array
    {
        $instanceIds = array_values(array_unique(array_map(static fn (SecurityPatch $p): int => $p->service_instance_id, $latest)));
        $names = array_values(array_unique(array_map(static fn (SecurityPatch $p): string => $p->name, $latest)));
        $advisories = [];
        $open = [];

        $rows = DB::table('security_findings')
            ->where('team_id', $teamId)
            ->whereIn('service_instance_id', $instanceIds)
            ->whereIn('name', $names)
            ->where('status', '!=', 'dismissed')
            ->get(['service_instance_id', 'ecosystem', 'name', 'version', 'group_key', 'status']);

        foreach ($rows as $row) {
            $key = $this->key(Cast::id($row->service_instance_id ?? null), Cast::string($row->ecosystem ?? null), Cast::string($row->name ?? null), Cast::string($row->version ?? null));

            if (! isset($latest[$key])) {
                continue;
            }

            $advisories[$key][Cast::string($row->group_key ?? null)] = true;

            if (($row->status ?? null) === 'open') {
                $open[$key] = true;
            }
        }

        return [$advisories, $open];
    }

    private function key(int $instance, string $ecosystem, string $name, string $version): string
    {
        return implode("\0", [$instance, $ecosystem, $name, $version]);
    }
}
