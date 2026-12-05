import { Link } from '@inertiajs/react';
import { LayoutDashboard } from 'lucide-react';
import type { ReactNode } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { DeviceImage, DEVICE_LABEL } from '@/components/devices/device-image';
import { MetaLine } from '@/components/patterns/meta-line';
import { StatusIcon, StatusPill, serverStatus } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { deviceKind, deviceStatus, specParts } from '@/features/servers/format';
import { pathLabels } from '@/features/servers/mesh-status';
import { approve, index, show } from '@/routes/servers';
import { cn } from '@/lib/utils';

/** Present-tense role words for "Ready to …". */
const readyWords: Record<App.Enums.ServerRole, string> = {
    runtime: 'run apps',
    edge: 'serve traffic',
    build: 'build',
    registry: 'store images',
};

function Check({
    state,
    children,
}: {
    state: 'done' | 'progress';
    children: ReactNode;
}) {
    return (
        <li className="flex items-center gap-2 type-small">
            {state === 'done' ? (
                <StatusIcon state="active" />
            ) : (
                <Spinner className="size-3.5 text-muted-foreground" />
            )}
            <span
                className={
                    state === 'done'
                        ? 'text-foreground'
                        : 'text-muted-foreground'
                }
            >
                {children}
            </span>
        </li>
    );
}

/**
 * The magic moment (flows §10 step 5): the dashboard's server and the new
 * one, joined by the private network line once it's up, and what's ready.
 */
function Proof({
    server,
    otherServers,
}: {
    server: App.Data.Servers.ServerData;
    otherServers: number;
}) {
    const mesh = server.mesh;
    const meshExpected = otherServers > 0 && !server.isControlPlane;
    const path = mesh?.state === 'connected' ? mesh.pathToControlPlane : null;
    const online = server.status === 'online';
    const roles = server.roles.map((role) => readyWords[role]).filter(Boolean);

    return (
        <div className="flex w-full max-w-md flex-col gap-4">
            {meshExpected && (
                <div
                    className="flex items-center gap-3"
                    aria-label={
                        path
                            ? `${server.name} reaches the dashboard’s server ${path === 'direct' ? 'directly' : 'through a relay'}`
                            : `${server.name} is joining the private network`
                    }
                >
                    <span className="flex shrink-0 items-center gap-2 rounded-lg border bg-card px-2.5 py-1.5 type-small">
                        <LayoutDashboard
                            aria-hidden="true"
                            className="size-3.5 text-muted-foreground"
                        />
                        Dashboard
                    </span>
                    <span className="relative flex flex-1 items-center">
                        <span
                            aria-hidden="true"
                            className={cn(
                                'h-0 w-full border-t-[1.5px] border-(--signal)',
                                path === 'relay' && 'border-dashed',
                                path === null && 'border-dotted opacity-60',
                            )}
                        />
                        <span className="absolute left-1/2 -translate-x-1/2 rounded-full border bg-card px-2 type-small whitespace-nowrap text-muted-foreground">
                            {path === null ? 'Connecting…' : pathLabels[path]}
                        </span>
                    </span>
                    <span className="shrink-0 rounded-lg border bg-card px-2.5 py-1.5 type-small">
                        {server.name}
                    </span>
                </div>
            )}
            <ul className="flex flex-col gap-1.5 text-left">
                <Check state={online ? 'done' : 'progress'}>
                    Reports to the dashboard every few seconds
                </Check>
                {meshExpected && (
                    <Check state={path ? 'done' : 'progress'}>
                        {path
                            ? `On the private network, ${pathLabels[path].toLowerCase()}`
                            : 'Joining the private network'}
                    </Check>
                )}
                {roles.length > 0 && (
                    <Check state={online ? 'done' : 'progress'}>
                        Ready to {roles.join(roles.length > 2 ? ', ' : ' and ')}
                    </Check>
                )}
            </ul>
        </div>
    );
}

export function Connected({
    server,
    canApprove,
    otherServers,
}: {
    server: App.Data.Servers.ServerData;
    canApprove: boolean;
    otherServers: number;
}) {
    const { state, label } = serverStatus[server.status];
    const kind = deviceKind(server);
    const looksLike =
        server.device?.model && server.device.model !== 'Container'
            ? server.device.model
            : DEVICE_LABEL[kind];
    const facts = [looksLike, ...specParts(server.specs)];
    const waiting = server.status === 'pending_approval';

    return (
        <div
            role="status"
            aria-live="polite"
            className="flex flex-col items-center gap-4 rounded-xl bg-recessed px-6 py-8 text-center motion-safe:animate-enter"
        >
            <DeviceImage
                device={kind}
                status={deviceStatus(server.status)}
                size={220}
            />
            <div className="flex flex-col items-center gap-2">
                <div className="flex items-center gap-2">
                    <span className="type-heading">{server.name}</span>
                    <StatusPill state={state} label={label} />
                </div>
                <MetaLine className="justify-center type-small text-muted-foreground">
                    {facts}
                </MetaLine>
            </div>
            {waiting ? (
                canApprove ? (
                    <div className="flex flex-col items-center gap-2">
                        <p className="max-w-[48ch] type-small text-muted-foreground">
                            It connected and is waiting for your approval.{' '}
                            <Link
                                href={show(server.id)}
                                className="text-signal underline-offset-4 hover:underline"
                            >
                                Compare its key
                            </Link>{' '}
                            first if you like.
                        </p>
                        <ConfirmAction
                            trigger="Approve"
                            title={`Approve ${server.name}?`}
                            description="It starts receiving apps and tasks from this dashboard right away."
                            confirmLabel="Approve server"
                            form={approve.form(server.id)}
                        />
                    </div>
                ) : (
                    <p className="type-small text-muted-foreground">
                        An admin needs to approve it before apps run there.
                    </p>
                )
            ) : (
                <>
                    <Proof server={server} otherServers={otherServers} />
                    <div className="flex flex-wrap justify-center gap-2">
                        <Button asChild>
                            <Link href={show(server.id)}>
                                Open {server.name}
                            </Link>
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href={index()}>All servers</Link>
                        </Button>
                    </div>
                </>
            )}
        </div>
    );
}
