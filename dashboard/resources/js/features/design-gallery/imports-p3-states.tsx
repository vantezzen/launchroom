import type { ReactNode } from 'react';
import { useState } from 'react';
import { BucketForm } from '@/features/add-service/bucket-form';
import { CopyLatestList } from '@/features/imports/cutover-view';
import { DockerHostForm } from '@/features/imports/docker-host-form';
import { NeedsYouList } from '@/features/imports/needs-you';
import { ProjectRunCard } from '@/features/imports/run-view';
import type { ItemActions } from '@/features/imports/run-view';
import { IngressSwitchCard } from '@/features/servers/ingress-switch-card';
import { COPY_LATEST, runProjects } from './imports-sample';

/*
 * Imports phase 3 (D141 to D145): a Docker host to read, the switch of a
 * server installed beside another platform, Bucket services and their
 * import, the copy of a volume on the same server and the measured final
 * copy behind a maintenance page.
 */

export const title = 'Imports, phase 3';

type Item = App.Data.Imports.Pages.ImportRunItemData;
type Question = App.Data.Imports.NeedsYouQuestion;
type SwitchView = App.Data.Servers.IngressSwitchViewData;

const noop = () => {};
const actions: ItemActions = { onRetry: noop, onSkip: noop };
const inDays = (days: number) =>
    new Date(Date.now() + days * 86_400_000).toISOString();
const minutesAgo = (minutes: number) =>
    new Date(Date.now() - minutes * 60_000).toISOString();

function Frame({
    id,
    label,
    children,
}: {
    id: string;
    label: string;
    children: ReactNode;
}) {
    return (
        <section id={id} className="flex min-w-0 scroll-mt-20 flex-col gap-4">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="mx-auto flex w-full max-w-[768px] min-w-0 flex-col gap-8 rounded-2xl bg-background p-4 ring-1 ring-border sm:p-8">
                {children}
            </div>
        </section>
    );
}

const HOSTS: App.Data.Imports.Pages.ImportDockerHostData[] = [
    {
        id: 'srv_fra1',
        name: 'fra-1',
        online: true,
        allowedUntil: null,
        command: 'sudo ./launchroom host-inspection on',
        controlPlane: true,
    },
    {
        id: 'srv_nuc',
        name: 'home-nuc',
        online: true,
        allowedUntil: inDays(6),
        command:
            'curl -fsSL https://dash.acme.dev/install/server.sh | sudo env LR_HOST_INSPECTION=on sh',
        controlPlane: false,
    },
];

function DockerHost({ initial }: { initial: string }) {
    const [value, setValue] = useState<string | null>(initial);

    return <DockerHostForm hosts={HOSTS} value={value} onChange={setValue} />;
}

const SWITCH: SwitchView = {
    status: 'standby',
    platform: 'dokploy',
    ports: [
        { port: 80, free: false, process: null },
        { port: 443, free: false, process: null },
    ],
    portsFree: false,
    lastError: null,
    switchedAt: null,
    switchBackUntil: null,
    certificatesReady: 3,
    certificatesTotal: 5,
    crowdedDomain: null,
    crowdedHosts: 0,
    dnsProvider: true,
    swarm: 'manager',
    canSwitch: true,
};

const item = (
    patch: Partial<Item> &
        Pick<Item, 'id' | 'kind' | 'label' | 'step' | 'status'>,
): Item => ({
    key: patch.id,
    detail: null,
    steps: [],
    failedStep: null,
    message: null,
    expectedBytes: null,
    copiedBytes: null,
    attempts: 1,
    startedAt: minutesAgo(3),
    finishedAt: null,
    href: null,
    question: null,
    resumeAt: null,
    canRetry: false,
    canSkip: false,
    skipWarning: null,
    canCopyLatest: false,
    canUpload: false,
    ...patch,
});

function bucketRun(): App.Data.Imports.Pages.ImportRunProjectData {
    const project = runProjects('running')[0];

    return {
        ...project,
        volumes: [
            item({
                id: 'iri_vol_uploads',
                kind: 'volume',
                label: 'shop_uploads → /data',
                detail: 'Copied from the server while its containers are stopped',
                steps: ['upload', 'fill', 'filled'],
                step: 'fill',
                status: 'running',
                expectedBytes: 412_000_000,
                copiedBytes: 188_000_000,
            }),
        ],
        buckets: [
            item({
                id: 'iri_bucket_media',
                kind: 'bucket',
                label: 'media → storage',
                detail: 'S3 at Railway',
                steps: ['list_files', 'copy_files', 'files_copied'],
                step: 'copy_files',
                status: 'running',
                message: '1,204 of 3,890 files',
                expectedBytes: 2_400_000_000,
                copiedBytes: 790_000_000,
            }),
            item({
                id: 'iri_bucket_avatars',
                kind: 'bucket',
                label: 'avatars → storage',
                steps: ['list_files', 'copy_files', 'files_copied'],
                step: 'files_copied',
                status: 'done',
                message: '212 files copied, 18.4 MB.',
                finishedAt: minutesAgo(1),
            }),
        ],
    };
}

const VOLUME_QUESTION: Question = {
    id: 'volume_data:shop/app:/data',
    type: 'volume_data',
    wait: 'deploy',
    subject: 'shop/app:/data',
    title: 'Bring the files of app (/data)',
    choices: ['copy_from_server', 'upload', 'start_empty'],
    project: 'p:shop',
    detail: 'The volume shop_uploads is on fra-1, the server this project moves to.',
    answer: null,
    variable: null,
    service: 'app',
    suggestion: null,
    servers: [],
    unlock: null,
    registry: null,
    mountPath: '/data',
    volume: 'shop_uploads',
    extension: null,
    command: null,
    repository: null,
    default: null,
};

export default function ImportsP3States() {
    return (
        <div className="flex flex-col gap-12">
            <Frame
                id="p3-docker-host-off"
                label="Docker host: reading not allowed on the server yet"
            >
                <DockerHost initial="srv_fra1" />
            </Frame>
            <Frame
                id="p3-docker-host-on"
                label="Docker host: reading allowed for 6 more days"
            >
                <DockerHost initial="srv_nuc" />
            </Frame>
            <Frame
                id="p3-switch-held"
                label="Switch this server: the old proxy still holds 80 and 443"
            >
                <IngressSwitchCard serverId="srv_fra1" view={SWITCH} />
            </Frame>
            <Frame
                id="p3-switch-free"
                label="Switch this server: ports free, Switch now"
            >
                <IngressSwitchCard
                    serverId="srv_fra1"
                    view={{
                        ...SWITCH,
                        ports: [
                            { port: 80, free: true, process: null },
                            { port: 443, free: true, process: null },
                        ],
                        portsFree: true,
                    }}
                />
            </Frame>
            <Frame
                id="p3-switch-public"
                label="Switch this server: switched, certificates arriving"
            >
                <IngressSwitchCard
                    serverId="srv_fra1"
                    view={{
                        ...SWITCH,
                        status: 'public',
                        ports: [],
                        portsFree: true,
                        switchedAt: minutesAgo(4),
                        switchBackUntil: inDays(7),
                    }}
                />
            </Frame>
            <Frame id="p3-bucket-add" label="Add a Bucket service">
                <BucketForm submit={noop} processing={false} errors={{}} />
            </Frame>
            <Frame
                id="p3-run-buckets"
                label="Run: a volume copied on the server, two buckets"
            >
                <ProjectRunCard
                    project={bucketRun()}
                    actions={actions}
                    cutoverHref="#"
                />
            </Frame>
            <Frame
                id="p3-volume-confirm"
                label="Needs input: copy a volume on the same server (type its name)"
            >
                <NeedsYouList
                    questions={[VOLUME_QUESTION]}
                    source="docker_host"
                    onAnswer={noop}
                />
            </Frame>
            <Frame
                id="p3-final-copy"
                label="Switch domains: measured final copy, one running behind a maintenance page"
            >
                <CopyLatestList
                    databases={[
                        { ...COPY_LATEST[0], running: true, canRun: false },
                        {
                            ...COPY_LATEST[0],
                            itemId: 'iri_pg_ledger',
                            label: 'ledger-db → ledger',
                            copiedAt: minutesAgo(30),
                            estimate:
                                'The first copy took 14 s for 86 MB (90 rows), so the final copy takes about as long.',
                        },
                    ]}
                    sourceLabel="Dokploy"
                    onCopy={noop}
                />
            </Frame>
        </div>
    );
}
