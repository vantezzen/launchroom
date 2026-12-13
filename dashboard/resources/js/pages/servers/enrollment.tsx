import { Head } from '@inertiajs/react';
import { Page, PageHeader } from '@/components/patterns/page';
import { Wizard } from '@/components/patterns/wizard';
import {
    ADD_SERVER_DESCRIPTION,
    ADD_SERVER_STEPS,
    machine as findMachine,
    roleSummary,
} from '@/features/servers/add-server';
import type { Machine } from '@/features/servers/add-server';
import {
    ConnectStep,
    ExpiredCommand,
} from '@/features/servers/add-server-connect';
import type { ServerCommands } from '@/features/servers/add-server-connect';
import { Connected } from '@/features/servers/add-server-connected';
import { PublicEntryProgress } from '@/features/servers/public-entry';
import { RemovePendingButton } from '@/features/servers/remove-pending';
import { create, index } from '@/routes/servers';
import { useLiveProps } from '@/hooks/use-live-props';
import { useState } from 'react';

type Props = {
    enrollment: App.Data.Servers.EnrollmentData;
    /** Linux and Mac command; only on the first view (the join token is shown once). */
    commands: ServerCommands | null;
    controlPlaneUrl: string;
    /** The kind picked in step 1, stored with the enrollment (D116). */
    machine: Machine | null;
    canApprove: boolean;
    canCancel: boolean;
    /** The team's other servers: the connected card shows the link to the dashboard's server. */
    otherServers?: number;
    /** Public server in front (D151): the check from outside, then the move. */
    publicEntry?: {
        status: App.Enums.Servers.PublicEntryStatus | null;
        error: string | null;
    } | null;
};

const POLL_MS = 2000;

/**
 * Add a server, step 3 (flows §10): the command for the kind of machine,
 * then a live wait that turns into the detected device when the server
 * connects, with approval in place when it's required.
 */
export default function Enrollment({
    enrollment,
    commands: sentCommands,
    controlPlaneUrl,
    machine,
    canApprove,
    canCancel,
    otherServers = 0,
    publicEntry = null,
}: Props) {
    // The join token is only sent on the first view; keep the commands for this page's lifetime.
    const [commands] = useState(sentCommands);
    const server = enrollment.server;
    const waiting =
        (server === null && !enrollment.expired) ||
        server?.status === 'pending_approval';
    // After approval, keep watching until the private network link is up.
    const joining =
        server !== null &&
        server.status === 'online' &&
        otherServers > 0 &&
        !server.isControlPlane &&
        server.mesh?.state !== 'connected';
    const picked = findMachine(machine);
    // A public server in front: keep watching until it took the traffic.
    const entryChecking =
        publicEntry !== null &&
        server?.status === 'online' &&
        publicEntry.status !== 'moved';

    useLiveProps(['enrollment', 'canApprove', 'publicEntry'], {
        while: waiting || joining || entryChecking,
        everyMs: POLL_MS,
    });

    return (
        <>
            <Head title="Add a server" />

            <Page size="narrow">
                <PageHeader
                    title="Add a server"
                    description={ADD_SERVER_DESCRIPTION}
                />

                <Wizard
                    steps={ADD_SERVER_STEPS.map((step, i) => ({
                        ...step,
                        summary:
                            i === 0
                                ? picked?.label
                                : i === 1
                                  ? roleSummary(enrollment.roles)
                                  : undefined,
                    }))}
                    current={2}
                >
                    {server !== null ? (
                        <div className="flex flex-col gap-4">
                            <Connected
                                server={server}
                                canApprove={canApprove}
                                otherServers={otherServers}
                            />
                            {publicEntry && server.status === 'online' && (
                                <PublicEntryProgress
                                    name={server.name}
                                    status={publicEntry.status}
                                    error={publicEntry.error}
                                />
                            )}
                        </div>
                    ) : enrollment.expired ? (
                        <ExpiredCommand machine={picked?.value ?? null} />
                    ) : (
                        <ConnectStep
                            commands={commands}
                            machine={picked?.value ?? null}
                            expiresAt={enrollment.expiresAt}
                            controlPlaneUrl={controlPlaneUrl}
                        />
                    )}
                </Wizard>

                {canCancel && server === null && (
                    <div className="flex flex-col gap-3 border-t pt-6 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-col gap-0.5">
                            <p className="type-body font-medium">
                                {enrollment.expired
                                    ? 'Don’t need it anymore?'
                                    : 'Changed your mind?'}
                            </p>
                            <p className="type-small text-muted-foreground">
                                {enrollment.expired
                                    ? 'It never connected, so nothing runs there.'
                                    : 'Removing it makes the command stop working.'}
                            </p>
                        </div>
                        <RemovePendingButton
                            target={{
                                kind: 'enrollment',
                                id: enrollment.id,
                                name: enrollment.name,
                            }}
                            label="Remove this pending server"
                        />
                    </div>
                )}
            </Page>
        </>
    );
}

Enrollment.layout = {
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: 'Add server', href: create() },
    ],
};
