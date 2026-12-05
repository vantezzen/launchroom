import type { ReactNode } from 'react';
import { HibernationSettingsView } from '@/features/service-settings/hibernation-section';
import { ScalingSection } from '@/features/service-settings/scaling-section';
import { ScheduleSection } from '@/features/service-settings/schedule-section';
import type { SettingsContext } from '@/features/service-settings/settings-context';

/**
 * W6 (D121): Settings → Hibernation when it isn't available (the reason
 * once, on the cards, "Why?" closed and open), Scaling when one replica
 * doesn't fit on the only server, and a schedule on custom days. Sample
 * data; buttons post nowhere useful.
 */

export const title = 'Hibernation, scaling and schedule';

const ROUTE = ['prj_gallery', 'env_gallery', 'svc_gallery'] as const;
const noop = async () => {};

const consumerText =
    'worker connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.';

const unavailable: App.Data.Hibernation.ServiceHibernationData = {
    mode: 'off',
    idleMinutes: 30,
    idleOptions: [15, 30, 60, 240, 1440],
    canManage: true,
    canOperate: true,
    updateUrl: '#',
    dismissUrl: '#',
    wakeUrl: '#',
    hibernateUrl: '#',
    recommendation: null,
    paused: null,
    status: null,
    preview: null,
    eligibility: {
        offered: true,
        general: {
            code: 'private_consumers',
            text: consumerText,
            fix: 'canvas',
        },
        startMs: 400,
        scheduler: null,
        modes: [
            { mode: 'hold', available: true, reason: null, note: null },
            { mode: 'wake_screen', available: true, reason: null, note: null },
        ],
        warnings: [],
        monitorHint: null,
        checks: [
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
                ok: false,
                text: consumerText,
                reason: {
                    code: 'private_consumers',
                    text: consumerText,
                    fix: 'canvas',
                },
            },
        ],
    },
};

const server: App.Data.Canvas.PlacementServerOptionData = {
    id: 'srv_fra1',
    name: 'fra-1',
    status: 'online',
    labels: {},
    platform: 'linux/amd64',
    eligible: true,
    reason: null,
    replicas: 1,
    planned: 0,
    device: null,
    location: null,
    cpus: 2,
    memoryMb: 1024,
    reservedMemoryMb: 256,
    cpuInUse: 0.6,
    memoryInUseMb: 890,
    freeMemoryMb: 126,
    limitCpus: 6,
    limitMemoryMb: 3072,
    allowPreviews: true,
    allowProduction: true,
} as App.Data.Canvas.PlacementServerOptionData;

const node = {
    id: 'svc_gallery',
    name: 'web',
    slug: 'web',
    kind: 'app',
    subtitle: 'acme/shop',
    logo: 'node',
    capabilities: { web: true, listens: true, built: true, stateful: false },
    status: { deploymentId: 'dpl_gallery' },
} as unknown as App.Data.Canvas.CanvasNodeData;

function context(
    settings: Partial<App.Data.Canvas.ServiceSettingsData>,
    kind: 'app' | 'cron' = 'app',
): SettingsContext {
    return {
        route: [...ROUTE],
        node: { ...node, kind } as App.Data.Canvas.CanvasNodeData,
        settings: {
            scaling: {
                replicas: 1,
                cpus: 0.5,
                memoryMb: 512,
                placementLabels: {},
                strategy: 'spread',
                allowServers: [],
                denyServers: [],
            },
            replicasRange: { min: 0, max: 10 },
            replicaWarnings: [],
            placement: null,
            volumes: [],
            deploy: { schedule: null },
            ...settings,
        } as unknown as App.Data.Canvas.ServiceSettingsData,
        canUpdate: true,
        canDelete: true,
    };
}

const scaling = context({
    placement: {
        servers: [server],
        issue: null,
        environmentKind: 'production',
        planError:
            'There isn’t enough free memory on fra-1. A replica needs about 128 MB, and fra-1 has 126 MB left.',
        stateful: false,
        pinnedServer: null,
        measuredMemoryMb: 128,
        replicaMemoryMb: 128,
    },
});

const customDays = context(
    {
        deploy: {
            schedule: { cron: '30 3 * * 1,3,5', timeZone: 'Europe/Berlin' },
        } as unknown as App.Data.Services.DeploySettings,
    },
    'cron',
);

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="@container/settings min-w-0 rounded-2xl border bg-background p-5">
                <div className="@container/page min-w-0">{children}</div>
            </div>
        </div>
    );
}

export function W6ResourcesStates() {
    return (
        <div className="grid gap-8">
            <State label="Hibernation: not available, Why? closed">
                <HibernationSettingsView
                    data={unavailable}
                    name="web"
                    host="web.acme.dev"
                    route={ROUTE}
                    saving={false}
                    save={noop}
                    refresh={() => {}}
                    navigate={() => {}}
                />
            </State>
            <State label="Hibernation: not available, Why? open">
                <HibernationSettingsView
                    data={unavailable}
                    name="web"
                    host="web.acme.dev"
                    route={ROUTE}
                    saving={false}
                    save={noop}
                    refresh={() => {}}
                    navigate={() => {}}
                    whyOpen
                />
            </State>
            <State label="Scaling: 1 replica doesn’t fit on the only server">
                <ScalingSection context={scaling} />
            </State>
            <State label="Schedule: custom days, 24 h, time zone beside the time">
                <ScheduleSection context={customDays} />
            </State>
        </div>
    );
}

export default W6ResourcesStates;
