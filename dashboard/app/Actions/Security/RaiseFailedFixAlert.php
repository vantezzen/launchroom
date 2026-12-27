<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Actions\Alerts\RaiseAlert;
use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Security\SecurityPatchStatus;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityPatch;
use App\Support\Links;
use App\Support\Security\FixGroup;
use Illuminate\Support\Collection;

/**
 * An automatic security fix that didn't go live (D140, docs/22 §10): one
 * notification per package, on the `vulnerability` rule and the package's
 * subject (`security:<fix key>`), so it shares the alert with "Action needed"
 * for the same package. When the package has "Action needed" findings their
 * alert says it (RaiseVulnerabilityAlert); this raises the alert only for
 * packages without one. Marks the package's failed patches notified either
 * way. Successes never notify. Resolved by the evaluation once no open
 * finding of the package waits on a failed fix.
 */
final readonly class RaiseFailedFixAlert
{
    public function __construct(
        private RaiseAlert $raise,
    ) {}

    /**
     * @param  Collection<int, SecurityPatch>  $patches  failed, not yet notified, of one package
     */
    public function handle(Collection $patches, bool $urgent): void
    {
        $lead = $patches->first();

        if (! $lead instanceof SecurityPatch) {
            return;
        }

        $open = SecurityFinding::query()
            ->where('team_id', $lead->team_id)
            ->where('ecosystem', $lead->ecosystem)
            ->where('name', $lead->name)
            ->where('status', 'open')
            ->whereIn('service_instance_id', $patches->pluck('service_instance_id')->all())
            ->exists();

        if (! $urgent && $open) {
            $lead->loadMissing(['team', 'serviceInstance.service', 'environment.project']);
            $instances = $patches->unique('service_instance_id')->values();
            $single = $instances->count() === 1;
            $service = $lead->serviceInstance->service->name;
            $failure = $lead->failure !== null ? rtrim($lead->failure, '.').'.' : null;
            $key = FixGroup::key($lead->ecosystem, $lead->name);

            $this->raise->handle(new AlertSignal(
                team: $lead->team,
                rule: AlertRule::Vulnerability,
                subject: 'security:'.$key,
                title: mb_substr($single
                    ? "launchroom couldn’t update {$lead->name} in {$service} automatically"
                    : "launchroom couldn’t update {$lead->name} automatically in {$instances->count()} services", 0, 200),
                summary: mb_substr(implode(' ', array_filter([
                    $single
                        ? "{$service} keeps running {$lead->name} {$lead->from_version}. The update to {$lead->to_version} didn’t go live."
                        : "The update to {$lead->to_version} didn’t go live, so the services keep running the version they had.",
                    $failure,
                ])), 0, 1000),
                severity: AlertSeverity::Warning,
                href: Links::security(fragment: $key),
                project: $single ? $lead->environment->project : null,
                environment: $single ? $lead->environment : null,
                serviceInstance: $single ? $lead->serviceInstance : null,
                facts: [
                    'Package' => mb_substr("{$lead->name} {$lead->from_version}", 0, 200),
                    'Update to' => $lead->to_version,
                    ...($single ? [] : ['Services' => (string) $instances->count()]),
                ],
                occurrence: substr(hash('sha256', $patches->pluck('id')->sort()->implode(',')), 0, 32),
            ));
        }

        SecurityPatch::query()
            ->whereKey($patches->pluck('id')->all())
            ->where('status', SecurityPatchStatus::Failed->value)
            ->whereNull('notified_at')
            ->update(['notified_at' => now()]);
    }
}
