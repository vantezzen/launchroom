import type { ReactNode } from 'react';
import {
    PreviewSettingsSection,
    PullRequestsNeeded,
} from '@/features/previews/preview-settings-section';

export const title = 'Previews settings';

const environment = (
    id: string,
    name: string,
    kind: App.Enums.EnvironmentKind,
): App.Data.Canvas.EnvironmentData => ({
    id,
    name,
    slug: name,
    kind,
    branch: null,
    tagPattern: null,
    autoDeployPaused: false,
    keepsRuntimeLogs: true,
    runtimeLogDays: 7,
});

function settings(
    overrides: Partial<App.Data.Previews.PreviewSettingsData>,
): App.Data.Previews.PreviewSettingsData {
    return {
        enabled: true,
        baseEnvironmentId: null,
        effectiveBaseId: 'env_prod',
        targetBranches: null,
        requiredLabel: null,
        maxConcurrent: 3,
        maxConcurrentRange: { min: 1, max: 20 },
        expiryDays: 7,
        expiryDaysRange: { min: 0, max: 90 },
        forkPolicy: 'off',
        protection: true,
        protectionExceptions: [],
        allowProductionClone: false,
        hasBypassSecret: false,
        bypassHeader: 'X-Launchroom-Bypass',
        cloneLimitMb: 1024,
        baseOptions: [
            environment('env_prod', 'production', 'production'),
            environment('env_staging', 'staging', 'persistent'),
        ],
        services: [],
        canManage: true,
        canAllowProductionClone: true,
        hibernation: true,
        hibernationIdleMinutes: 30,
        hibernationMode: 'wake_screen',
        hibernationIdleOptions: [5, 15, 30, 60, 120, 360, 1440],
        pullRequestProvider: 'github',
        ...overrides,
    };
}

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex max-w-3xl flex-col gap-3">
            <p className="type-small text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

/**
 * Project settings → Previews (U31, D120): a project without a connected
 * repository gets one card; with one, the switch, and once on, three
 * decisions plus Advanced with its summary.
 */
export default function W5PreviewsStates() {
    return (
        <div className="flex flex-col gap-12">
            <State label="Not on GitHub, GitLab or Gitea (built from a public URL)">
                <PullRequestsNeeded enabled={false} canManage />
            </State>
            <State label="Connected, previews off">
                <PreviewSettingsSection
                    project="prj_gallery"
                    settings={settings({ enabled: false })}
                />
            </State>
            <State label="On: three decisions, the rest under Advanced">
                <PreviewSettingsSection
                    project="prj_gallery"
                    settings={settings({})}
                />
            </State>
        </div>
    );
}
