import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { cancel, show } from '@/routes/deployments';
import { ChannelEvents } from '@/components/channel-events';
import { shortSha } from '@/lib/format';
import { channelName } from '@/lib/realtime';
import type { LiveStatus } from '@/features/service-status/live-status';
import {
    contradictsLive,
    statusOf,
} from '@/features/service-status/live-status';
import { liveStatusKey } from '@/features/service-status/store';
import { queryClient } from '@/lib/query-client';
import { isCancellable, isInProgress } from './format';

type Update = App.Data.Broadcasts.DeploymentUpdatedData;

/** One toast per deployment outcome, however many listeners are mounted. */
const announced = new Set<string>();

/** Environments whose open canvas shows the first deployment's card (D166, D185) instead of toasts. */
const momentCanvases = new Map<string, number>();

/**
 * The canvas of this environment is open and shows the first deployment's
 * card: what the server marks as on it gets no toasts there. Returns the undo.
 */
export function showLiveMomentsOn(environmentId: string): () => void {
    momentCanvases.set(
        environmentId,
        (momentCanvases.get(environmentId) ?? 0) + 1,
    );

    return () => {
        const left = (momentCanvases.get(environmentId) ?? 1) - 1;

        if (left > 0) {
            momentCanvases.set(environmentId, left);
        } else {
            momentCanvases.delete(environmentId);
        }
    };
}

/** What a running deployment is doing, for its progress toast. */
const DOING: Partial<Record<App.Enums.DeploymentStatus, string>> = {
    queued: 'Waiting for a build server',
    building: 'Building',
    releasing: 'Running the release command',
    rolling_out: 'Rolling out',
    health_checking: 'Checking health',
    routing: 'Switching traffic',
};

function deploymentArgs(project: string, event: Update) {
    return {
        project,
        environment: event.environmentId,
        deployment: event.deploymentId,
    };
}

/**
 * "web is live" with Visit (the site) and Details (the deployment), and
 * "web failed to deploy" with See why. The toast id is the deployment's,
 * so the outcome replaces its progress toast. A first deployment whose
 * canvas is open shows on its card there instead (D166, D185).
 */
function announceOutcome(project: string, name: string, event: Update) {
    const key = `${event.deploymentId}:${event.status}`;

    if (announced.has(key)) {
        return;
    }

    announced.add(key);

    // Never "is live" when the store already knows better (D108): a late
    // event after the container crashed or the service was stopped.
    if (
        shownOnCanvas(event) ||
        (event.status === 'active' && storeContradictsLive(event))
    ) {
        toast.dismiss(event.deploymentId);

        return;
    }

    const open = () => router.visit(show(deploymentArgs(project, event)).url);
    const options = { id: event.deploymentId, duration: 6_000 };

    if (event.status === 'active') {
        const site = event.url;

        watchLiveToast(event);
        toast.success(`${name} is live`, {
            ...options,
            description: undefined,
            // Visit leads; sonner draws `cancel` first, so Details sits left of it.
            action: site
                ? {
                      label: 'Visit',
                      onClick: () =>
                          window.open(site, '_blank', 'noopener,noreferrer'),
                  }
                : { label: 'Details', onClick: open },
            cancel: site ? { label: 'Details', onClick: open } : undefined,
        });
    } else if (event.status === 'failed') {
        toast.error(`${name} failed to deploy`, {
            ...options,
            description: undefined,
            action: { label: 'See why', onClick: open },
            cancel: undefined,
        });
    } else if (event.status === 'ready') {
        toast.info(`${name} is ready to promote`, {
            ...options,
            description: undefined,
            action: { label: 'Open', onClick: open },
            cancel: undefined,
        });
    }
}

function shownOnCanvas(event: Update): boolean {
    return event.liveMoment && momentCanvases.has(event.environmentId);
}

function storeContradictsLive(event: Update): boolean {
    return contradictsLive(
        statusOf(
            queryClient.getQueryData<LiveStatus>(
                liveStatusKey(event.environmentId),
            ),
            event.serviceId,
        ),
        event.deploymentId,
    );
}

/** "is live" toasts still showing: dropped once the store contradicts them. */
const liveToasts = new Map<string, Update>();
let watching = false;

function watchLiveToast(event: Update) {
    liveToasts.set(event.deploymentId, event);
    window.setTimeout(() => liveToasts.delete(event.deploymentId), 7_000);

    if (watching) {
        return;
    }

    watching = true;
    queryClient.getQueryCache().subscribe(() => {
        liveToasts.forEach((shown, id) => {
            if (storeContradictsLive(shown)) {
                toast.dismiss(id);
                liveToasts.delete(id);
            }
        });
    });
}

function isOutcome(status: App.Enums.DeploymentStatus): boolean {
    return status === 'active' || status === 'failed' || status === 'ready';
}

/**
 * Deploy outcome toasts for the open project (flows §5, design-system §6
 * "async outcomes") when a deployment of these environments finishes.
 * Realtime only (Reverb): without it there is no event to announce, and the
 * pages' polling shows the state. Mounted once, by the project layout.
 */
function DeployOutcomeToasts({
    project,
    environments,
    names,
}: {
    project: string;
    environments: string[];
    /** Service public id → name. */
    names: Record<string, string>;
}) {
    const onEvent = (event: Update | null) => {
        // Only a status that just changed is an outcome: progress nudges
        // resend the current status of deployments that finished long ago.
        if (!event || !event.statusChanged || !isOutcome(event.status)) {
            return;
        }

        announceOutcome(
            project,
            names[event.serviceId] ?? event.serviceName ?? 'A deployment',
            event,
        );
    };

    return (
        <>
            {environments.map((environment) => (
                <ChannelEvents
                    key={environment}
                    channel={channelName('environments', environment)}
                    event="deployment.updated"
                    pollMs={3_600_000}
                    onEvent={onEvent}
                />
            ))}
        </>
    );
}

type NamedProps = {
    nodes?: { id: string; name: string }[];
    serviceOptions?: { id: string; name: string }[];
    services?: { id: string; name: string }[] | number;
    deployment?: { serviceId: string; serviceName: string };
};

/**
 * The project's deploy outcome toasts: the project layout mounts it. Watches
 * the project's persistent environments (and the open preview) and names
 * the service from whatever the current page already knows.
 */
export function ProjectDeployToasts() {
    const { props } = usePage<
        App.Data.Canvas.ProjectShellPropsData & NamedProps
    >();
    const watched = props.environments
        .filter((item) => item.kind !== 'preview')
        .map((item) => item.id);

    if (props.environment && !watched.includes(props.environment.id)) {
        watched.push(props.environment.id);
    }

    const names: Record<string, string> = {};
    const lists = [
        props.nodes,
        props.serviceOptions,
        Array.isArray(props.services) ? props.services : undefined,
    ];

    for (const list of lists) {
        for (const item of list ?? []) {
            names[item.id] = item.name;
        }
    }

    if (props.deployment) {
        names[props.deployment.serviceId] = props.deployment.serviceName;
    }

    return (
        <DeployOutcomeToasts
            project={props.project.id}
            environments={watched}
            names={names}
        />
    );
}

/**
 * The deployments the signed-in member started follow them on every page
 * (NAV-4, DPL-10): a progress toast while it runs ("Deploying web
 * (3b7d5e1)", "Building") with Open and, while it can still stop, Cancel; the
 * outcome replaces it. Their own channel (`members.<id>`) carries only
 * their deployments' status changes. The app shell mounts it.
 */
export function MyDeployToasts() {
    const props = usePage().props;
    const member = props.realtime?.member ?? null;
    // On a project's pages, another project's deploys stay in Activity (U10).
    const openProject =
        (props as { project?: { id?: string } | null }).project?.id ?? null;

    if (member === null) {
        return null;
    }

    const onEvent = (event: Update | null) => {
        if (!event || !event.statusChanged || event.projectId === null) {
            return;
        }

        if (openProject !== null && event.projectId !== openProject) {
            return;
        }

        const project = event.projectId;
        const name = event.serviceName ?? 'A deployment';

        if (isOutcome(event.status)) {
            announceOutcome(project, name, event);

            return;
        }

        if (
            event.status === 'cancelled' ||
            event.status === 'superseded' ||
            shownOnCanvas(event)
        ) {
            toast.dismiss(event.deploymentId);

            return;
        }

        if (!isInProgress(event.status)) {
            return;
        }

        const args = deploymentArgs(project, event);
        const sha = shortSha(event.commitSha);

        toast.loading(
            sha ? `Deploying ${name} (${sha})` : `Deploying ${name}`,
            {
                id: event.deploymentId,
                description: DOING[event.status] ?? undefined,
                duration: Infinity,
                action: {
                    label: 'Open',
                    onClick: () => router.visit(show(args).url),
                },
                cancel: isCancellable(event.status)
                    ? {
                          label: 'Cancel',
                          onClick: () =>
                              router.post(
                                  cancel(args).url,
                                  {},
                                  { preserveScroll: true, preserveState: true },
                              ),
                      }
                    : undefined,
            },
        );
    };

    return (
        <ChannelEvents
            channel={channelName('members', member)}
            event="deployment.updated"
            pollMs={3_600_000}
            onEvent={onEvent}
        />
    );
}
