import type { ReactNode } from 'react';
import { HandledView } from '@/features/handled/handled-view';
import { SystemsBadge } from '@/features/handled/systems-badge';
import type { HandledView as View } from '@/features/handled/use-system-status';

/**
 * Quiet confidence (D167, docs/08 §26) with sample data: the systems badge
 * in each state (desktop and phone widths) and the System status view
 * for all ok, one and several things that need attention, a fresh install, and
 * one and several servers. Links go nowhere useful.
 */
export const title = 'Systems badge and System status';

const MIN = 60_000;
const ago = (minutes: number) =>
    new Date(Date.now() - minutes * MIN).toISOString();

type Server = App.Data.Systems.HandledServerData;
type Row = App.Data.Systems.HandledRowData;
type Item = App.Data.Attention.AttentionItemData;

const dashboardServer: Server = {
    id: 'srv_home',
    name: 'home-1',
    status: 'online',
    device: 'minipc',
    roles: ['edge', 'runtime', 'build'],
    isControlPlane: true,
    workloads: 14,
    href: '#',
    cpu: { tone: 'active', text: 'Gets its full CPU.', href: null },
};

const servers: Server[] = [
    dashboardServer,
    {
        id: 'srv_pi',
        name: 'pi-garage',
        status: 'online',
        device: 'sbc',
        roles: ['runtime'],
        isControlPlane: false,
        workloads: 3,
        href: '#',
        cpu: null,
    },
    {
        id: 'srv_vps',
        name: 'vps-eu',
        status: 'online',
        device: 'cloud',
        roles: ['runtime', 'build'],
        isControlPlane: false,
        workloads: 6,
        href: '#',
        cpu: {
            tone: 'warning',
            text: 'Other machines on its host take 14 % of its CPU.',
            href: '#',
        },
    },
];

const rows: Row[] = [
    {
        key: 'backups',
        title: 'Backups',
        sentence: 'Last backup 3 hours ago. A restore was tested 2 days ago.',
        tone: 'active',
        value: '21',
        unit: 'backups this week',
        href: '#',
        action: 'Open backups',
    },
    {
        key: 'certificates',
        title: 'Certificates',
        sentence: 'The next one renews automatically in 12 days.',
        tone: 'active',
        value: '6',
        unit: 'domains on HTTPS',
        href: null,
        action: null,
    },
    {
        key: 'security_updates',
        title: 'Security updates',
        sentence: 'The last one moved openssl to 3.0.15 yesterday.',
        tone: 'active',
        value: '4',
        unit: 'security updates in 30 days',
        href: '#',
        action: 'Open Security',
    },
    {
        key: 'recoveries',
        title: 'Restarts and rollbacks',
        sentence:
            'Services that stop responding are restarted, and a release that fails after going live is rolled back.',
        tone: 'active',
        value: '3',
        unit: 'fixed this week',
        href: null,
        action: null,
    },
    {
        key: 'hardening',
        title: 'Server hardening',
        sentence: 'Automatic security updates and login protection are on.',
        tone: 'active',
        value: '3 of 3',
        unit: 'servers',
        href: null,
        action: null,
    },
    {
        key: 'watchdog',
        title: 'launchroom itself',
        sentence:
            'The dashboard, background jobs and live updates are restarted when they stop responding.',
        tone: 'active',
        value: null,
        unit: null,
        href: '#',
        action: 'Open System',
    },
];

const freshRows: Row[] = [
    {
        key: 'backups',
        title: 'Backups',
        sentence:
            'Add a backup destination and every database and volume is backed up each day.',
        tone: 'idle',
        value: null,
        unit: null,
        href: '#',
        action: 'Add a backup destination',
    },
    {
        key: 'certificates',
        title: 'Certificates',
        sentence:
            'Every domain gets an HTTPS certificate with automatic renewal.',
        tone: 'idle',
        value: null,
        unit: null,
        href: null,
        action: null,
    },
    {
        key: 'recoveries',
        title: 'Restarts and rollbacks',
        sentence:
            'Services that stop responding are restarted, and a release that fails after going live is rolled back.',
        tone: 'idle',
        value: '0',
        unit: 'fixed this week',
        href: null,
        action: null,
    },
];

const recoveries: App.Data.Systems.RecoveryStoryData[] = [
    {
        id: 'r1',
        kind: 'unresponsive',
        title: 'web stopped responding',
        outcome: 'Restarted, back in 8 seconds.',
        context: 'acme-store',
        at: ago(95),
        href: '#',
    },
    {
        id: 'r2',
        kind: 'rolled_back',
        title: 'api’s new version failed after it went live',
        outcome:
            'Rolled back, the previous version was live again in 41 seconds.',
        context: 'acme-store',
        at: ago(60 * 26),
        href: '#',
    },
    {
        id: 'r3',
        kind: 'watchdog',
        title: 'Background jobs stopped responding',
        outcome: 'Restarted by launchroom.',
        context: null,
        at: ago(60 * 70),
        href: '#',
    },
];

const backupItem: Item = {
    key: 'backup:control_plane',
    kind: 'backup',
    state: 'failed',
    title: 'launchroom’s own backup failed',
    context: null,
    detail: 'The bucket refused the upload',
    at: ago(40),
    href: '#',
    action: 'See why',
};

const items: Item[] = [
    backupItem,
    {
        key: 'server:srv_pi',
        kind: 'server',
        state: 'warning',
        title: 'pi-garage is offline',
        context: null,
        detail: 'Last seen 12 minutes ago',
        at: ago(12),
        href: '#',
        action: 'Open',
    },
    {
        key: 'paused:env_prod',
        kind: 'paused',
        state: 'warning',
        title: 'Auto-deploy is paused after a rollback',
        context: 'acme-store',
        detail: null,
        at: ago(60 * 26),
        href: '#',
        action: 'Review',
    },
];

const allOk: View = {
    status: { state: 'ok', count: 0, items: [] },
    servers,
    rows,
    recoveries,
    recoveryCount: 3,
};

const oneServer: View = {
    status: { state: 'ok', count: 0, items: [] },
    servers: [{ ...dashboardServer, cpu: null }],
    rows: rows.filter((row) => row.key !== 'watchdog'),
    recoveries: [],
    recoveryCount: 0,
};

const fresh: View = {
    status: { state: 'empty', count: 0, items: [] },
    servers: [],
    rows: freshRows,
    recoveries: [],
    recoveryCount: 0,
};

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-small text-muted-foreground">{label}</p>
            <div className="rounded-2xl border bg-background p-6 shadow-card sm:p-8">
                {children}
            </div>
        </div>
    );
}

export default function QcHandledStates() {
    return (
        <div className="flex flex-col gap-10">
            <div className="flex flex-col gap-3">
                <p className="type-small text-muted-foreground">
                    Badge, at the right of the team top bar
                </p>
                <div className="flex flex-wrap items-center gap-3 rounded-xl border bg-background px-4 py-3">
                    <SystemsBadge status={{ state: 'ok', count: 0 }} />
                    <SystemsBadge status={{ state: 'needs_you', count: 1 }} />
                    <SystemsBadge status={{ state: 'needs_you', count: 3 }} />
                </div>
                <p className="type-small text-muted-foreground">
                    Phones show the icon and the count. A team without an
                    approved server shows no badge.
                </p>
            </div>

            <Frame label="All systems ok, three servers">
                <HandledView view={allOk} />
            </Frame>

            <Frame label="One item needs attention">
                <HandledView
                    view={{
                        ...allOk,
                        status: {
                            state: 'needs_you',
                            count: 1,
                            items: [backupItem],
                        },
                    }}
                />
            </Frame>

            <Frame label="Several items need attention">
                <HandledView
                    view={{
                        ...allOk,
                        status: { state: 'needs_you', count: 3, items },
                    }}
                />
            </Frame>

            <Frame label="One server, a quiet week">
                <HandledView view={oneServer} />
            </Frame>

            <Frame label="Fresh install, nothing connected yet">
                <HandledView view={fresh} />
            </Frame>
        </div>
    );
}
