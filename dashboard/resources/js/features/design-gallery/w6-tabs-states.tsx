import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CommandBar } from '@/features/commands/command-bar';
import { remoteAccessKeys } from '@/features/remote-access/api';
import type { AccessKind, Panel } from '@/features/remote-access/api';
import { ConsoleView } from '@/features/sessions/console-tab';
import { DataView } from '@/features/sessions/data-tab';
import {
    AdvancedSection,
    SupportDetails,
    supportSummary,
} from '@/features/service-settings/advanced-section';
import { CopyButton } from '@/components/copy-button';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { DangerZone } from '@/features/service-settings/danger-zone';
import { GeneralSection } from '@/features/service-settings/general-section';
import type { SettingsContext } from '@/features/service-settings/settings-context';

/**
 * W6 (D121): the service panel's Console, Data and Commands starts and the
 * Advanced, General and Danger zone pages with sample data, for review and
 * screenshots. Buttons do nothing here.
 */

export const title = 'Service panel tabs and settings pages';

const ref = {
    project: 'prj_gallery',
    environment: 'env_gallery',
    service: 'svc_gallery',
};

const replicas: App.Data.Sessions.SessionReplicaData[] = [
    {
        workload: 'wl_web_1',
        slot: 1,
        label: 'Replica 1',
        serverId: 'srv_fra1',
        serverName: 'fra-1',
        phase: 'running',
    },
    {
        workload: 'wl_web_2',
        slot: 2,
        label: 'Replica 2',
        serverId: 'srv_fra2',
        serverName: 'fra-2',
        phase: 'unhealthy',
    },
];

function panel(kind: AccessKind): Panel {
    return {
        kind,
        available: true,
        unavailableReason: null,
        requesterPrefix: null,
        replicas,
        engineLabel: kind === 'database' ? 'Postgres' : null,
        idleMinutes: 15,
        durations: [3600],
        defaultDuration: 3600,
        accesses: [],
        serviceName: kind === 'database' ? 'postgres' : 'web',
        environmentName: 'production',
        volumeId: null,
        mountPath: null,
        volumeServer: null,
        writable: false,
    };
}

/** Seeded so the access buttons render without a request. */
function GalleryQueries({ children }: { children: ReactNode }) {
    const [client] = useState(() => {
        const queries = new QueryClient({
            defaultOptions: {
                queries: { retry: false, refetchOnMount: false },
            },
        });
        queries.setQueryData(remoteAccessKeys.panel(ref, 'ssh'), panel('ssh'));
        queries.setQueryData(
            remoteAccessKeys.panel(ref, 'database'),
            panel('database'),
        );

        return queries;
    });

    return (
        <QueryClientProvider client={client}>{children}</QueryClientProvider>
    );
}

const node = {
    id: 'svc_gallery',
    name: 'web',
    slug: 'web',
    kind: 'app',
    subtitle: 'acme/shop',
    logo: 'laravel',
    privateAddress: 'http://web.internal:8080',
    capabilities: { web: true, listens: true, built: true },
} as unknown as App.Data.Canvas.CanvasNodeData;

const settings = {
    domains: [
        {
            id: 'dom_1',
            hostname: 'web-production-acme-shop.203-0-113-7.sslip.io',
            kind: 'generated',
        },
    ],
    detected: null,
    source: { type: 'git', image: null },
    placement: null,
    scaling: { replicas: 2, cpus: 1, memoryMb: 512 },
    deploy: {
        port: 8080,
        entrypoint: null,
        capabilities: [],
        files: [],
    },
    privateHost: 'web.internal',
    volumes: [],
    enabled: true,
    advanced: {
        serviceId: 'svc_01JDEMO7Q3K8XWT2M5N9P4R6S',
        instanceId: 'svi_01JDEMO8A2B3C4D5E6F7G8H9J',
        environmentId: 'env_01JDEMO9K8J7H6G5F4E3D2C1B',
        networkName: 'lr-env-01jdemo9k8j7h6g5f4e3d2c1b',
        imageRepository: 'registry.internal/acme/shop',
        image: 'registry.internal/acme/shop@sha256:3b7d5e1c9a',
        activeDeploymentId: 'dpl_01JDEMOAB12CD34EF56GH78JK',
        workloads: [
            {
                id: 'wl_01JDEMOWEB1',
                server: 'fra-1',
                phase: 'running',
                containerId: '7f3a9c2e1b4d5a6f',
                restartCount: 0,
            },
            {
                id: 'wl_01JDEMOWEB2',
                server: 'fra-2',
                phase: 'running',
                containerId: '2c8e4b1a9d7f3e5c',
                restartCount: 1,
            },
        ],
        capabilityOptions: [
            {
                name: 'NET_BIND_SERVICE',
                label: 'Listen on ports below 1024',
                description: 'For images that serve on port 80 or 443.',
            },
        ],
        rootImage: false,
    },
} as unknown as App.Data.Canvas.ServiceSettingsData;

const context: SettingsContext = {
    route: [ref.project, ref.environment, ref.service],
    node,
    settings,
    canUpdate: true,
    canDelete: true,
};

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="@container/settings min-w-0 rounded-2xl border bg-background p-5">
                {children}
            </div>
        </div>
    );
}

export default function W6TabsStates() {
    return (
        <GalleryQueries>
            <div className="grid gap-8">
                <State label="Console: start, two replicas">
                    <ConsoleView
                        serviceRef={ref}
                        data={{
                            available: true,
                            unavailableReason: null,
                            replicas,
                            shells: ['', '/bin/bash', '/bin/sh'],
                            record: false,
                            idleMinutes: 15,
                            maxMinutes: 240,
                            sessions: [],
                            recovery: null,
                        }}
                        refresh={() => undefined}
                    />
                </State>
                <State label="Data: start with Connect from your computer">
                    <DataView
                        serviceRef={{ ...ref }}
                        data={{
                            available: true,
                            unavailableReason: null,
                            engine: 'postgres',
                            engineLabel: 'Postgres',
                            dialect: 'sql',
                            countsLater: true,
                            replica: replicas[0],
                            idleMinutes: 15,
                            history: [],
                        }}
                        refresh={() => undefined}
                    />
                </State>
                <State label="Commands: empty bar, Run quiet but enabled">
                    <CommandBar
                        blocked={null}
                        placeholder={['php', 'artisan', 'about']}
                        timeout={600}
                        timeouts={[60, 600, 3600]}
                        onTimeoutChange={() => undefined}
                        onRun={() => Promise.resolve()}
                        error={null}
                    />
                </State>
                <State label="Commands: blocked, reason under the bar">
                    <CommandBar
                        blocked="Commands run in a copy of the live version. Deploy web first."
                        placeholder={null}
                        timeout={600}
                        timeouts={[600]}
                        onTimeoutChange={() => undefined}
                        onRun={() => Promise.resolve()}
                        error={null}
                    />
                </State>
                <State label="General: glance cards and Internal name">
                    <GeneralSection context={context} navigate={() => {}} />
                </State>
                <State label="Advanced: Details for support collapsed">
                    <AdvancedSection context={context} />
                </State>
                <State label="Advanced: Details for support opened">
                    <SupportDetails summary={supportSummary(2, 0)} defaultOpen>
                        <SettingsCard title="Identifiers">
                            {[
                                ['Service', settings.advanced.serviceId],
                                ['Instance', settings.advanced.instanceId],
                                [
                                    'Environment',
                                    settings.advanced.environmentId,
                                ],
                            ].map(([label, value]) => (
                                <SettingsRow key={label} label={label}>
                                    <code className="min-w-0 truncate type-mono-small text-muted-foreground">
                                        {value}
                                    </code>
                                    <CopyButton value={value} label={value} />
                                </SettingsRow>
                            ))}
                        </SettingsCard>
                    </SupportDetails>
                </State>
                <State label="Danger zone">
                    <DangerZone context={context} />
                </State>
            </div>
        </GalleryQueries>
    );
}

export { W6TabsStates };
