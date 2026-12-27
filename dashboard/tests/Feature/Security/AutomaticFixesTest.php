<?php

declare(strict_types=1);

use App\Actions\Security\DismissFinding;
use App\Actions\Security\EvaluateSecurityFindings;
use App\Data\Audit\AuditActor;
use App\Data\Security\DismissFindingData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertStatus;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\DismissReason;
use App\Enums\Security\FindingLevel;
use App\Enums\Security\SecurityFindingStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\Deployment;
use App\Models\Security\SecurityFinding;
use App\Models\Team;
use App\Queries\Security\AutomaticFixes;
use App\Queries\Security\FixGroups;
use App\Queries\Security\SecurityServiceRefs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Alerts;
use Tests\Support\Projects;
use Tests\Support\Security;

/*
| Automatic security fixes in the security center (D140, docs/22 §5.2 A8 and
| A9, §5.7, §10): what an automatic fix covers is "Fixing automatically"
| (quiet, never counted), a failed or stalled one falls back to the rules,
| a failed one notifies once per package, a deployed one shows under
| "Fixed automatically"; the new impact rule re-evaluates existing findings.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Security::fakeDns();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    CarbonImmutable::setTestNow('2026-12-06 12:00:30');
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Alerts::channel($this->team, $this->owner);
    $this->server = Security::server($this->team);
    $this->project = Projects::create($this->team, 'Shop');
    [$this->service, $this->instance, $this->deployment] = Security::liveService($this->project, 'api', image: '127.0.0.1:5000/apps/x@'.Security::DIGEST, securityUpdates: true);
    $this->inventory = Security::inventory($this->deployment, [Security::component('npm', 'lodash', '4.17.20')]);
    Security::advisory('GHSA-35jh-r3h4-6jhm', ['aliases' => ['CVE-2021-23337'], 'cve_ids' => ['CVE-2021-23337']]);
    Security::match('npm', 'lodash', '4.17.20', ['GHSA-35jh-r3h4-6jhm']);
    $this->evaluate = fn (): array => resolve(EvaluateSecurityFindings::class)->handle($this->team);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function firingVulnerabilityAlert(): ?Alert
{
    return Alert::query()->where('rule', AlertRule::Vulnerability->value)->where('status', AlertStatus::Firing->value)->first();
}

/** The same service, now live with lodash 4.17.21. */
function deployFixedLodash(object $test): Deployment
{
    $fixed = $test->deployment->replicate(['inventory_id']);
    $fixed->forceFill(['public_id' => null, 'status' => 'active', 'image' => '127.0.0.1:5000/apps/x@sha256:'.str_repeat('b', 64)])->save();
    Security::inventory($fixed, [Security::component('npm', 'lodash', '4.17.21')]);
    $test->instance->forceFill(['active_deployment_id' => $fixed->id])->save();

    return $fixed;
}

test('an urgent finding an automatic fix covers is "Fixing automatically": no alert, no investigation, not counted', function (): void {
    $counts = ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();

    expect($counts)->toBe(['open' => 1, 'actionNeeded' => 0, 'resolved' => 0])
        ->and($finding->level)->toBe(FindingLevel::Fixing)
        ->and($finding->auto_fix)->toBe(AutoFixState::Expected)
        ->and($finding->auto_fix_since)->not->toBeNull()
        ->and($finding->investigation_id)->toBeNull()
        ->and($finding->notified_at)->toBeNull()
        ->and(FixGroups::count($this->team->id))->toBe(0)
        ->and(Alert::query()->count())->toBe(0);
});

test('an expected fix that never starts falls back to "Action needed" after an hour and notifies', function (): void {
    ($this->evaluate)();

    CarbonImmutable::setTestNow('2026-12-06 12:45:30');
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->level)->toBe(FindingLevel::Fixing);

    CarbonImmutable::setTestNow('2026-12-06 13:01:00');
    ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();

    expect($finding->level)->toBe(FindingLevel::ActionNeeded)
        ->and($finding->auto_fix)->toBe(AutoFixState::Stalled)
        ->and(FixGroups::count($this->team->id))->toBe(1)
        ->and(firingVulnerabilityAlert())->not->toBeNull();

    // It stays urgent: the hour isn't restarted by the next evaluation.
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->level)->toBe(FindingLevel::ActionNeeded);
});

test('a pending fix keeps it quiet; a failed one makes it "Action needed" and the alert says so', function (): void {
    $patch = Security::patch($this->instance, 'lodash', '4.17.20', '4.17.21');
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->auto_fix)->toBe(AutoFixState::Pending)
        ->and(SecurityFinding::query()->sole()->level)->toBe(FindingLevel::Fixing);

    $patch->transitionTo(SecurityPatchStatus::Failed, 'The build failed');
    ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();
    $alert = firingVulnerabilityAlert();

    expect($finding->level)->toBe(FindingLevel::ActionNeeded)
        ->and($finding->auto_fix)->toBe(AutoFixState::Failed)
        ->and($finding->checks->toCollection()->firstWhere('rule', 'A9')?->label)->toBe('The automatic update to 4.17.21 didn’t go live')
        ->and($alert?->title)->toBe('api uses lodash 4.17.20, which has a critical vulnerability')
        ->and($alert?->summary)->toContain('The automatic update didn’t go live.')
        ->and($patch->refresh()->notified_at)->not->toBeNull()
        ->and(Alert::query()->count())->toBe(1);
});

test('a failed fix of a package that isn’t urgent notifies once on its own and resolves once the version is gone', function (): void {
    Security::advisory('GHSA-35jh-r3h4-6jhm', ['cwe_ids' => ['CWE-1333'], 'summary' => 'ReDoS in lodash']);
    $patch = Security::patch($this->instance, 'lodash', '4.17.20', '4.17.21');
    ($this->evaluate)();
    expect(Alert::query()->count())->toBe(0);

    $patch->transitionTo(SecurityPatchStatus::Failed, 'Rolled back after the health check failed');
    ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();
    $alert = firingVulnerabilityAlert();

    expect($finding->level)->toBe(FindingLevel::WorthKnowing)
        ->and($finding->reasons)->toBe(['denial_of_service'])
        ->and($alert?->title)->toBe('launchroom couldn’t update lodash in api automatically')
        ->and($alert?->summary)->toBe('api keeps running lodash 4.17.20. The update to 4.17.21 didn’t go live. Rolled back after the health check failed.');

    $notified = $alert?->notified_at;
    CarbonImmutable::setTestNow('2026-12-06 14:00:30');
    ($this->evaluate)();
    expect(Alert::query()->count())->toBe(1)
        ->and(firingVulnerabilityAlert()?->notified_at?->equalTo($notified))->toBeTrue();

    deployFixedLodash($this);
    ($this->evaluate)();

    expect($finding->refresh()->status)->toBe(SecurityFindingStatus::Resolved)
        ->and(firingVulnerabilityAlert())->toBeNull();
});

test('a deployed fix resolves the finding without a notification and shows under "Fixed automatically"', function (): void {
    $patch = Security::patch($this->instance, 'lodash', '4.17.20', '4.17.21', lockfile: 'package-lock.json');
    ($this->evaluate)();

    $fixed = deployFixedLodash($this);
    $patch->forceFill(['deployment_id' => $fixed->id])->save();
    $patch->transitionTo(SecurityPatchStatus::Deployed);
    ($this->evaluate)();

    $fixes = resolve(AutomaticFixes::class)->handle($this->team->id, new SecurityServiceRefs);

    expect(SecurityFinding::query()->sole()->status)->toBe(SecurityFindingStatus::Resolved)
        ->and(Alert::query()->count())->toBe(0)
        ->and($fixes?->vulnerabilities)->toBe(1)
        ->and($fixes?->services)->toBe(1)
        ->and($fixes?->pending)->toBe(0)
        ->and($fixes?->fixes)->toHaveCount(1)
        ->and($fixes?->fixes[0]->status)->toBe('deployed')
        ->and($fixes?->fixes[0]->fromVersion)->toBe('4.17.20')
        ->and($fixes?->fixes[0]->toVersion)->toBe('4.17.21')
        ->and($fixes?->fixes[0]->lockfile)->toBe('package-lock.json')
        ->and($fixes?->fixes[0]->service->name)->toBe('api')
        ->and($fixes?->fixes[0]->deploymentHref)->toContain($fixed->public_id);

    // Older than 30 days, it leaves the card.
    CarbonImmutable::setTestNow('2027-01-10 12:00:00');
    expect(resolve(AutomaticFixes::class)->handle($this->team->id, new SecurityServiceRefs))->toBeNull();
});

test('pending fixes are listed first; another team never sees them', function (): void {
    Security::patch($this->instance, 'lodash', '4.17.20', '4.17.21');
    ($this->evaluate)();

    $fixes = resolve(AutomaticFixes::class)->handle($this->team->id, new SecurityServiceRefs);
    expect($fixes?->pending)->toBe(1)
        ->and($fixes?->vulnerabilities)->toBe(0)
        ->and($fixes?->fixes[0]->vulnerabilities)->toBe(1)
        ->and(resolve(AutomaticFixes::class)->handle(Team::factory()->create()->id, new SecurityServiceRefs))->toBeNull();
});

test('nothing automatic for a service with security updates off, a Dockerfile build or a major update', function (Closure $setup, string $label): void {
    $setup($this);
    ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();

    expect($finding->level)->toBe(FindingLevel::ActionNeeded)
        ->and($finding->auto_fix)->toBe(AutoFixState::None)
        ->and($finding->checks->toCollection()->firstWhere('rule', 'A9')?->label)->toBe($label);
})->with([
    'switch off' => [fn (object $t) => $t->instance->forceFill(['security_updates' => false])->save(), 'Security updates are off for this service'],
    'Dockerfile' => [fn (object $t) => DB::table('deployments')->where('id', $t->deployment->id)->update(['plan' => json_encode(['summary' => ['builder' => 'dockerfile', 'builderReason' => 'dockerfile_detected']])]), 'Built from your Dockerfile, which launchroom doesn’t change'],
    'major update' => [fn () => Security::advisory('GHSA-35jh-r3h4-6jhm', ['cve_ids' => ['CVE-2021-23337'], 'affected' => [['ecosystem' => 'npm', 'name' => 'lodash', 'fixed' => ['5.0.1']]]]), 'The fix needs a major update (4.17.20 to 5.0.1)'],
]);

test('the new rules re-evaluate existing findings: a denial of service drops to "Other findings" and its alert resolves', function (): void {
    $this->instance->forceFill(['security_updates' => false])->save();
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->level)->toBe(FindingLevel::ActionNeeded)
        ->and(firingVulnerabilityAlert())->not->toBeNull();

    DB::table('advisories')->update(['cwe_ids' => json_encode(['CWE-400'])]);
    ($this->evaluate)();

    expect(SecurityFinding::query()->sole()->level)->toBe(FindingLevel::WorthKnowing)
        ->and(SecurityFinding::query()->sole()->reasons)->toBe(['denial_of_service'])
        ->and(firingVulnerabilityAlert())->toBeNull();
});

test('dismissed findings stay dismissed when the rules change or their automatic fix fails', function (): void {
    $patch = Security::patch($this->instance, 'lodash', '4.17.20', '4.17.21');
    ($this->evaluate)();
    $finding = SecurityFinding::query()->sole();
    resolve(DismissFinding::class)->handle($finding, new DismissFindingData(DismissReason::NotUsed), $this->owner, AuditActor::user($this->owner));

    $patch->transitionTo(SecurityPatchStatus::Failed, 'The build failed');
    ($this->evaluate)();

    expect($finding->refresh()->status)->toBe(SecurityFindingStatus::Dismissed)
        ->and($finding->level)->toBe(FindingLevel::ActionNeeded)
        ->and(firingVulnerabilityAlert())->toBeNull();
});
