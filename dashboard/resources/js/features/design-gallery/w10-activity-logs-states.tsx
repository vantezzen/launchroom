import type { ReactNode } from 'react';
import { MetaLine } from '@/components/patterns/meta-line';
import { ActivityFeed } from '@/features/activity/activity-feed';
import { WebServerToggle } from '@/features/log-explorer/log-explorer';
import { LogTable } from '@/features/log-explorer/log-table';
import type { LogEntry } from '@/features/log-explorer/types';
import { isQuietWebServerLine } from '@/features/log-explorer/types';
import { LogViewer } from '@/features/logs/log-viewer';
import type { LogLine, TimelineStep } from '@/features/logs/step-log';
import { useState } from 'react';

/**
 * W10 (D125): Activity and Logs of the UX sweep. Activity leads with the
 * alerts still open (count, three most urgent, the rest behind Open only),
 * kind icons, two-line alert text, alerts closed by a deletion folded into
 * one row and "Load older". Logs: the web server's notes tagged and hidden
 * behind "Show web server messages", the level word on phone rows, and a
 * live deployment's runtime logs closed. Sample data; links go nowhere.
 */

export const title = 'Activity and logs: open alerts, web server lines';

const now = Date.now();
const ago = (minutes: number) => new Date(now - minutes * 60_000).toISOString();

type Entry = App.Data.Activity.ActivityEntryData;

function entry(patch: Partial<Entry> & Pick<Entry, 'id' | 'title'>): Entry {
    return {
        kind: 'alert',
        at: ago(30),
        actor: null,
        detail: null,
        environmentId: null,
        environmentName: null,
        href: '#',
        projectId: 'prj_shop',
        projectName: 'shop',
        status: 'firing',
        sha: null,
        severity: 'warning',
        topic: null,
        ...patch,
    };
}

const openAlerts: App.Data.Activity.ActivityOpenAlertsData = {
    total: 51,
    entries: [
        entry({
            id: 'a1',
            title: 'Backup of postgres failed',
            detail: 'The bucket answered 403: the access key can’t write to launchroom-backups. Check the key’s permissions in Settings → Backups.',
            severity: 'critical',
            topic: 'backup',
            at: ago(12),
        }),
        entry({
            id: 'a2',
            title: 'Disk on fra-1 is 91% full',
            detail: 'Stop services you don’t need or free disk space on the server; launchroom can remove unused images for you.',
            topic: 'disk',
            projectName: null,
            at: ago(95),
        }),
        entry({
            id: 'a3',
            title: '5 security updates: openssl, lodash, next and 2 more',
            detail: 'Most urgent: openssl 3.0.13 in api can crash on a crafted certificate',
            topic: 'security',
            at: ago(300),
        }),
    ],
};

const feed: Entry[] = [
    entry({
        id: 'f1',
        kind: 'deploy',
        actor: 'Mara',
        title: 'deployed web to production',
        detail: 'Add order export to the admin',
        sha: '3b7d5e1',
        status: 'live',
        at: ago(8),
    }),
    openAlerts.entries[0],
    entry({
        id: 'f2',
        title: 'web is unhealthy',
        detail: 'Resolved after 14m. It answers its health check again.',
        status: 'resolved',
        topic: 'health',
        at: ago(70),
    }),
    entry({
        id: 'f3',
        kind: 'service',
        actor: null,
        title: 'hibernated the preview pr-42',
        status: null,
        severity: null,
        topic: 'hibernation',
        at: ago(160),
    }),
    entry({
        id: 'f4',
        title: 'Closed 4 alerts: the project was deleted',
        detail: 'web is unhealthy, Backup of postgres failed, Requests to web fail and 1 more',
        status: 'resolved',
        href: null,
        projectName: null,
        topic: 'closed',
        at: ago(200),
    }),
];

function Panel({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3 rounded-[14px] border bg-card p-5 shadow-card dark:shadow-none">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

const line = (
    id: string,
    minutes: number,
    message: string,
    patch: Partial<LogEntry> = {},
): LogEntry => ({
    id,
    time: ago(minutes),
    level: 'info',
    service: 'web',
    replica: '1',
    message,
    ...patch,
});

const logLines: LogEntry[] = [
    line(
        'l1',
        1,
        '[2026-11-22 15:35:37] production.ERROR: SQLSTATE[08006] connection to postgres refused',
        { level: 'error' },
    ),
    line('l2', 2, 'GET /orders 200 in 41ms'),
    line(
        'l3',
        3,
        '{"level":"warn","ts":1795362170.6,"logger":"http","msg":"HTTP/3 skipped because it requires TLS"}',
        { level: 'warning', webServer: true },
    ),
    line(
        'l4',
        3,
        '{"level":"info","ts":1795362170.6,"logger":"http.auto_https","msg":"automatic HTTPS is completely disabled for server"}',
        { webServer: true },
    ),
    line(
        'l5',
        3,
        '{"level":"warn","ts":1795362170.6,"msg":"Caddyfile input is not formatted; run \'caddy fmt --overwrite\' to fix inconsistencies"}',
        { level: 'warning', webServer: true },
    ),
    line(
        'l6',
        4,
        'Deprecated: Creation of dynamic property App\\Order::$total',
        { level: 'warning' },
    ),
    line('l7', 5, 'INFO  Server running on [http://0.0.0.0:8080]'),
];

function WebServerLines() {
    const [shown, setShown] = useState(false);
    const visible = shown
        ? logLines
        : logLines.filter((entry) => !isQuietWebServerLine(entry));

    return (
        <div className="flex flex-col gap-2">
            <p className="type-small text-muted-foreground">
                <MetaLine>
                    {`${visible.length} lines`}
                    <WebServerToggle
                        count={logLines.filter(isQuietWebServerLine).length}
                        shown={shown}
                        onToggle={() => setShown((value) => !value)}
                    />
                </MetaLine>
            </p>
            <div className="flex h-56 overflow-hidden rounded-lg border">
                <LogTable entries={visible} className="min-h-0 flex-1" />
            </div>
        </div>
    );
}

const steps: TimelineStep[] = [
    {
        section: 'build',
        status: 'succeeded',
        duration: '1m 12s',
        message: null,
    },
    { section: 'rollout', status: 'succeeded', duration: '9s', message: null },
    { section: 'health', status: 'succeeded', duration: '4s', message: null },
    { section: 'route', status: 'succeeded', duration: '1s', message: null },
];

const stepLines: LogLine[] = [
    ['build', '#8 [build 4/6] RUN composer install --no-dev'],
    ['build', 'Generating optimized autoload files'],
    ['rollout', 'Started web replica 1 on fra-1'],
    ['health', 'Health check passed on replica 1'],
    ['route', 'Traffic switched to the new version'],
    ['runtime', 'INFO  Server running on [http://0.0.0.0:8080]'],
    [
        'runtime',
        '{"level":"error","ts":1795363153.1,"logger":"http.handlers.php","msg":"PHP Warning: Undefined array key \\"total\\""}',
    ],
].map(([section, text], index) => ({
    number: index + 1,
    time: ago(20 - index),
    stream: 'stdout',
    text,
    section,
    step: null,
}));

export default function W10ActivityLogsStates() {
    return (
        <div className="grid gap-6">
            <Panel label="Activity: open alerts pinned first, kind icons, a folded deletion, Load older">
                <ActivityFeed
                    entries={feed}
                    url="#"
                    filters={{
                        project: null,
                        kind: null,
                        state: null,
                        limit: 50,
                    }}
                    projects={[
                        {
                            id: 'prj_shop',
                            name: 'shop',
                            iconUrl: null,
                            environmentId: null,
                        },
                        {
                            id: 'prj_blog',
                            name: 'blog',
                            iconUrl: null,
                            environmentId: null,
                        },
                    ]}
                    openAlerts={openAlerts}
                    hasMore
                />
            </Panel>

            <Panel label="Activity, Open only: the pinned group steps aside">
                <ActivityFeed
                    entries={[]}
                    url="#"
                    filters={{ project: null, kind: 'alerts', state: 'open' }}
                    openAlerts={{ total: 0, entries: [] }}
                />
            </Panel>

            <Panel label="Logs: web server notes hidden until shown, its errors and the app's lines stay">
                <WebServerLines />
            </Panel>

            <Panel label="A live deployment's Steps: runtime logs stay closed">
                <div className="h-80">
                    <LogViewer
                        steps={steps}
                        lines={stepLines}
                        hasMore={false}
                        loadingMore={false}
                        onLoadMore={() => undefined}
                        live
                        following={false}
                    />
                </div>
            </Panel>
        </div>
    );
}
