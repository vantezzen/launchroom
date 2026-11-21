import type { ReactNode } from 'react';
import { Status, StatusPill } from '@/components/status';
import { HibernationStrip } from '@/features/hibernation/hibernation-strip';
import { ServerHibernationLine } from '@/features/hibernation/server-hibernation';
import {
    AwakeThumbnail,
    WaitingThumbnail,
    WakeScreen,
    WakeScreenThumbnail,
} from '@/features/hibernation/wake-screen-preview';
import { HibernationSettingsView } from '@/features/service-settings/hibernation-section';

/**
 * Hibernation (D115, docs/24 §13) with sample data: the status words, the
 * wake screen, Settings → Hibernation in its main states, the 24 h strip
 * and the server's memory line. Buttons post nowhere useful.
 */

type Data = App.Data.Hibernation.ServiceHibernationData;
type Eligibility = App.Data.Hibernation.HibernationEligibilityData;

const HOUR = 3_600_000;
const at = (hoursAgo: number) =>
    new Date(Date.now() - hoursAgo * HOUR).toISOString();
const noop = async () => {};
const ROUTE = ['prj_demo', 'env_prod', 'svc_web'] as const;

const history: App.Data.Hibernation.HibernationSpanData[] = [
    { from: at(24), to: at(19), asleep: false },
    { from: at(19), to: at(11), asleep: true },
    { from: at(11), to: at(9.5), asleep: false },
    { from: at(9.5), to: at(3), asleep: true },
    { from: at(3), to: at(2.4), asleep: false },
    { from: at(2.4), to: at(0), asleep: true },
];

const okChecks: App.Data.Hibernation.HibernationCheckData[] = [
    {
        kind: 'domain',
        ok: true,
        text: 'Requests arrive at web.acme.dev.',
        reason: null,
    },
    {
        kind: 'server',
        ok: true,
        text: 'Runs on fra-1, the server that receives its requests.',
        reason: null,
    },
    {
        kind: 'network',
        ok: true,
        text: 'Nothing connects to web over the private network.',
        reason: null,
    },
];

const eligible: Eligibility = {
    offered: true,
    general: null,
    startMs: 420,
    scheduler: null,
    modes: [
        { mode: 'hold', available: true, reason: null, note: null },
        { mode: 'wake_screen', available: true, reason: null, note: null },
    ],
    warnings: [],
    monitorHint:
        'An uptime monitor on / keeps web awake. Point it at a health path such as /up.',
    checks: okChecks,
};

const asleep: App.Data.Hibernation.HibernationStatusData = {
    state: 'asleep',
    since: at(2.4),
    partial: false,
    server: 'fra-1',
    freedMb: 182,
    hibernatesAt: null,
    lastActivityAt: at(2.9),
    hold: null,
    holdText: null,
    lastWake: { at: at(3), trigger: 'request', outcome: 'ready', readyMs: 420 },
    refusedNeedMb: null,
    refusedAvailableMb: null,
    history,
    wakesToday: 2,
    averageReadyMs: 410,
};

const base: Data = {
    mode: 'off',
    idleMinutes: 30,
    idleOptions: [5, 15, 30, 60, 180, 720, 1440],
    eligibility: eligible,
    recommendation: null,
    status: null,
    paused: null,
    canManage: true,
    canOperate: true,
    updateUrl: '#',
    dismissUrl: '#',
    wakeUrl: '#',
    hibernateUrl: '#',
    preview: null,
};

const states: { label: string; data: Data }[] = [
    {
        label: 'Off, with the recommendation',
        data: {
            ...base,
            recommendation: {
                text: 'web had 12 requests in the last 7 days. Hibernation would free about 180 MB.',
                requests: 12,
                freedMb: 182,
            },
        },
    },
    {
        label: 'On, with a wake screen: hibernating',
        data: { ...base, mode: 'wake_screen', status: asleep },
    },
    {
        label: 'On, requests wait: awake, a deploy holds it',
        data: {
            ...base,
            mode: 'hold',
            status: {
                ...asleep,
                state: 'awake',
                since: at(0.2),
                freedMb: 0,
                hold: 'changing',
                holdText: 'web is being deployed.',
                history: history
                    .slice(0, 5)
                    .concat({ from: at(2.4), to: at(0), asleep: false }),
            },
        },
    },
    {
        label: 'Can’t wake: its server is short on memory',
        data: {
            ...base,
            mode: 'wake_screen',
            status: { ...asleep, refusedNeedMb: 420, refusedAvailableMb: 90 },
        },
    },
    {
        label: 'Blocked: another service connects privately',
        data: {
            ...base,
            eligibility: {
                ...eligible,
                general: {
                    code: 'private_consumers',
                    text: 'api connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.',
                    fix: 'canvas',
                },
                checks: [
                    okChecks[0],
                    okChecks[1],
                    {
                        kind: 'network',
                        ok: false,
                        text: 'api connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.',
                        reason: {
                            code: 'private_consumers',
                            text: 'api connects to web over the private network (WEB_URL).',
                            fix: 'canvas',
                        },
                    },
                ],
            },
        },
    },
    {
        label: 'Slow start and a scheduler in the build',
        data: {
            ...base,
            eligibility: {
                ...eligible,
                startMs: 34_000,
                modes: [
                    {
                        mode: 'hold',
                        available: false,
                        reason: 'web took 34 s to pass its health check after a recent start. Requests can wait 30 s at most. Use the wake screen, or make it start faster.',
                        note: null,
                    },
                    {
                        mode: 'wake_screen',
                        available: true,
                        reason: null,
                        note: 'Visitors see the wake screen for about 34 s.',
                    },
                ],
                scheduler: {
                    libraries: [
                        { library: 'node-cron', source: 'package.json' },
                    ],
                    text: 'web runs scheduled jobs in its own process (node-cron in package.json). They don’t run while it hibernates.',
                    acknowledged: false,
                    acknowledgedBy: null,
                },
                warnings: [
                    'web had 34 long-lived connections (WebSockets or event streams) in the last 7 days. An open connection keeps web awake, and connections close when it hibernates.',
                ],
            },
        },
    },
];

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3">
            <p className="type-small text-muted-foreground">{label}</p>
            <div className="rounded-2xl border border-dashed p-5 sm:p-6">
                {children}
            </div>
        </div>
    );
}

export default function HibernationStates() {
    return (
        <div className="grid gap-10">
            <Frame label="Status words: canvas, lists and ⌘K, then the panel header">
                <div className="flex flex-wrap items-center gap-x-8 gap-y-3">
                    <Status
                        state="idle"
                        cue="moon"
                        label="Hibernating"
                        detail="since 14:02"
                    />
                    <Status state="progress" label="Waking up" />
                    <Status
                        state="warning"
                        label="Can’t wake"
                        detail="its server is short on memory"
                    />
                    <Status state="active" label="Live" detail="woke 3s ago" />
                </div>
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <StatusPill
                        state="idle"
                        cue="moon"
                        label="Hibernating"
                        detail="since 14:02"
                    />
                    <StatusPill state="progress" label="Waking up" />
                    <StatusPill
                        state="active"
                        label="Live"
                        detail="woke 3s ago"
                    />
                </div>
            </Frame>

            <Frame label="The three modes’ pictures">
                <div className="flex flex-wrap gap-6">
                    <AwakeThumbnail host="web.acme.dev" />
                    <WakeScreenThumbnail host="web.acme.dev" />
                    <WaitingThumbnail host="web.acme.dev" />
                </div>
            </Frame>

            <Frame label="The wake screen (served by the edge; waking, after 20 s, short on memory)">
                <div className="grid gap-4 lg:grid-cols-3">
                    {(['waking', 'slow', 'refused'] as const).map((state) => (
                        <div
                            key={state}
                            className="overflow-hidden rounded-xl border"
                        >
                            <WakeScreen
                                host="pr-42-shop.preview.acme.dev"
                                state={state}
                                className="py-8"
                            />
                        </div>
                    ))}
                </div>
            </Frame>

            <Frame label="The last 24 hours">
                <HibernationStrip history={history} />
            </Frame>

            <Frame label="Server page: What runs here">
                <div className="overflow-hidden rounded-xl border bg-card shadow-card">
                    <ServerHibernationLine
                        hibernation={{
                            freedMb: 1240,
                            services: [
                                {
                                    name: 'web',
                                    project: 'shop',
                                    environment: 'production',
                                    since: at(2.4),
                                    freedMb: 182,
                                    href: '#',
                                },
                                {
                                    name: 'pr-42',
                                    project: 'shop',
                                    environment: 'pr-42',
                                    since: at(5),
                                    freedMb: 640,
                                    href: '#',
                                },
                                {
                                    name: 'docs',
                                    project: 'site',
                                    environment: 'production',
                                    since: at(20),
                                    freedMb: 418,
                                    href: '#',
                                },
                            ],
                            recommendation:
                                'admin had 3 requests in the last 7 days. Hibernation would free about 210 MB.',
                            recommendationHref: '#',
                        }}
                    />
                </div>
            </Frame>

            {states.map((state) => (
                <Frame
                    key={state.label}
                    label={`Settings → Hibernation: ${state.label}`}
                >
                    <HibernationSettingsView
                        data={state.data}
                        name="web"
                        host="web.acme.dev"
                        route={ROUTE}
                        saving={false}
                        save={noop}
                        refresh={() => {}}
                        navigate={() => {}}
                    />
                </Frame>
            ))}
        </div>
    );
}
