<?php

declare(strict_types=1);

namespace App\Data\Instance;

use App\Data\Backups\RecoveryKitStatusData;
use App\Data\Projects\ServerReadinessData;
use App\Data\Servers\ServerData;
use App\Data\Servers\SmallServerHintData;
use App\Data\SitePreviews\SitePreviewData;
use App\Data\Updates\UpdatePreferencesData;
use App\Enums\Git\GitProviderKind;
use App\Enums\Instance\OnboardingScope;
use Spatie\LaravelData\Data;

/**
 * The first-run checklist page (docs/08 §3.1): each step is derived from real
 * state; skipping and dismissing are stored in `instance_settings.onboarding`.
 */
final class OnboardingData extends Data
{
    /**
     * @param  list<OnboardingStepData>  $steps
     * @param  list<string>  $edgeAddresses  public addresses DNS must point at
     * @param  list<ServerData>  $downServers  the team's approved servers that are unreachable or offline (at most 3)
     */
    public function __construct(
        public array $steps,
        public OnboardingProgressData $progress,
        /** The control-plane server ("this server"), once it enrolled; for a team owner the team's first server. */
        public ?ServerData $server,
        public ?string $serverAddress,
        public bool $githubConnected,
        public ?string $githubAppName,
        public ?string $appsDomain,
        public array $edgeAddresses,
        /** The free sslip.io wildcard of the first server ("*.203-0-113-7.sslip.io"). */
        public ?string $freeWildcard,
        /** Host of the dashboard (the platform domain should differ, cookie isolation). */
        public string $dashboardHost,
        public bool $teamBackupsConfigured,
        public RecoveryKitStatusData $recoveryKit,
        public int $projectCount,
        public bool $canCreateProject,
        /** Install link of the team's GitHub App, returning to onboarding (`state=onboarding`). */
        public ?string $githubInstallUrl = null,
        /** First connected GitHub account ("acme") and its granted repositories. */
        public ?string $githubAccount = null,
        public int $githubRepositories = 0,
        /** A connected GitLab or Gitea account, when no GitHub account is. */
        public ?string $gitConnection = null,
        public ?GitProviderKind $gitProvider = null,
        /** May create the GitHub App inline (team owner/admin). */
        public bool $canConnectGitHub = false,
        /** Two-factor is off and the user hasn't said "Not now" (D33: recommended, never required). */
        public bool $recommendTwoFactor = false,
        /** The address step is done: true when DNS was verified then, false for "Continue anyway", null when set before the check existed. */
        public ?bool $appsDomainVerified = null,
        /** "This server is small" (docs/08 §14), null when hidden. */
        public ?SmallServerHintData $smallServerHint = null,
        /** The first app: live (step 4 is done) or its first deploy running. */
        public ?FirstAppData $firstApp = null,
        /** "Next steps" once nothing but skipped steps is left. */
        public OnboardingNextData $whatsNext = new OnboardingNextData(customDomain: false, invite: false),
        /** The instance owner's checklist, or a team owner's (U06: no platform domain, the team's own servers). */
        public OnboardingScope $scope = OnboardingScope::Instance,
        /** Whether the team has a server to deploy to (U06). */
        public ?ServerReadinessData $serverReadiness = null,
        /** Down servers the hero names instead of "ready" (U07). */
        public array $downServers = [],
        public int $downServerCount = 0,
        /** The dashboard's server runs beside another proxy (D141): the domain step needs a DNS provider. */
        public bool $besideProxy = false,
        /** A DNS provider is set up for the platform domain (docs/05 §5). */
        public bool $dnsProvider = false,
        /** Notification channels and who reports an outage of the dashboard (D181). */
        public OnboardingAlertsData $alerts = new OnboardingAlertsData,
        /** Automatic updates, part of the backups step; null in a team owner's checklist. */
        public ?UpdatePreferencesData $updates = null,
        public bool $canManageBackups = false,
        public ?string $backupDestinationName = null,
        /** The live first app's picture (D166). */
        public ?SitePreviewData $sitePreview = null,
    ) {}
}
