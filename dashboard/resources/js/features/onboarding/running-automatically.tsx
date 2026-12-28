import {
    Bell,
    CircleArrowUp,
    DatabaseBackup,
    GitBranch,
    LockKeyhole,
    RotateCw,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Section } from '@/components/patterns/section';
import { SitePreview, sitePreviewState } from '@/components/site-preview';
import { Status } from '@/components/status';
import { updateWindow } from '@/features/updates/update-preferences';
import { ServerDevice } from './server-summary';

type Onboarding = App.Data.Instance.OnboardingData;
type StepId = App.Enums.Instance.OnboardingStep;
type Row = { icon: LucideIcon; title: string; line: string };

/**
 * What launchroom takes care of on this install, only what is really set
 * up: an entry is missing when its step was skipped.
 */
export function automaticRows(data: Onboarding): Row[] {
    const done = (id: StepId) =>
        data.steps.some((step) => step.id === id && step.status === 'done');
    const rows: Row[] = [];

    if (done('github')) {
        rows.push({
            icon: GitBranch,
            title: 'Deploys',
            line: 'New commits in connected repositories deploy automatically.',
        });
    }

    rows.push({
        icon: RotateCw,
        title: 'Restarts',
        line: 'A service that crashes or stops responding is restarted.',
    });

    // Beside another proxy, certificates need the DNS provider (D141).
    if (!data.besideProxy || data.dnsProvider) {
        rows.push({
            icon: LockKeyhole,
            title: 'Certificates',
            line: 'HTTPS certificates are renewed before they expire.',
        });
    }

    if (done('backups')) {
        rows.push({
            icon: DatabaseBackup,
            title: 'Backups',
            line: `Databases and volumes are copied to ${data.backupDestinationName ?? 'your storage'} every day.`,
        });
    }

    if (data.updates?.autoUpdate) {
        rows.push({
            icon: CircleArrowUp,
            title: 'Updates',
            line: `New releases of launchroom install ${updateWindow(data.updates)}, after a backup.`,
        });
    }

    if (done('alerts')) {
        const channels = data.alerts.channels.filter(
            (channel) => channel.enabled,
        );
        const fallback = channels.some((channel) => channel.fallback);
        const { outage } = data.alerts;
        const more = channels.length - 1;

        rows.push({
            icon: Bell,
            title: 'Alerts',
            line:
                `Problems are sent to ${channels[0]?.name ?? 'your channel'}${more > 0 ? ` and ${more} more` : ''}` +
                (fallback && outage
                    ? outage.outsideServerName
                        ? `, also when ${outage.serverName} is down.`
                        : ', also when the dashboard is down.'
                    : '.'),
        });
    }

    return rows;
}

/**
 * Get started's end state (D181): the server with the first app's picture,
 * then what runs without anyone from now on.
 */
export function RunningAutomatically({ data }: { data: Onboarding }) {
    const { server, firstApp, sitePreview } = data;
    const showSite =
        firstApp?.hostname &&
        ['picture', 'icon'].includes(sitePreviewState(sitePreview));

    return (
        <Section title="Automatic maintenance">
            <div className="overflow-hidden rounded-xl border bg-card shadow-card">
                {server && (
                    <div className="flex items-end justify-center gap-6 border-b bg-recessed px-5 pt-6 sm:gap-10 sm:px-8">
                        <div className="flex min-w-0 flex-col items-center gap-1.5 pb-5">
                            <ServerDevice server={server} size={168} />
                            <span className="max-w-full truncate type-label">
                                {server.name}
                            </span>
                            <Status
                                state={
                                    server.status === 'online'
                                        ? 'active'
                                        : 'failed'
                                }
                                label={
                                    server.status === 'online'
                                        ? 'Online'
                                        : 'Offline'
                                }
                            />
                        </div>
                        {showSite && (
                            <a
                                href={`https://${firstApp.hostname}`}
                                target="_blank"
                                rel="noreferrer"
                                aria-label={`Open ${firstApp.hostname}`}
                                className="relative hidden h-44 w-72 shrink-0 rounded-t-[10px] focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none sm:block"
                            >
                                <SitePreview
                                    preview={sitePreview}
                                    host={firstApp.hostname}
                                    className="inset-0"
                                />
                            </a>
                        )}
                    </div>
                )}
                <ul className="grid gap-x-6 gap-y-5 p-5 sm:grid-cols-2">
                    {automaticRows(data).map(({ icon: Icon, title, line }) => (
                        <li key={title} className="flex items-start gap-3">
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-status-ok-soft text-status-ok">
                                <Icon aria-hidden="true" className="size-4" />
                            </span>
                            <span className="flex min-w-0 flex-col gap-0.5">
                                <span className="type-body font-medium">
                                    {title}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {line}
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </Section>
    );
}
