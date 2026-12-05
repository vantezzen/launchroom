import { Link } from '@inertiajs/react';
import { ArrowRight, Plus } from 'lucide-react';
import { DeviceImage } from '@/components/devices/device-image';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import {
    create as serversCreate,
    index as serversIndex,
} from '@/routes/servers';

type Readiness = App.Data.Projects.ServerReadinessData;

/** Whether the team can't deploy yet: no approved server. */
export function needsServer(readiness: Readiness | null | undefined): boolean {
    return (
        readiness !== null && readiness !== undefined && !readiness.hasServer
    );
}

/** The reason beside a disabled "Create and deploy" (U06). */
export function noServerReason(readiness: Readiness): string {
    if (readiness.waitingForApproval > 0) {
        return 'Approve the server that joined before deploying.';
    }

    return readiness.canAddServer
        ? 'Add a server first.'
        : 'An owner of this team adds a server first.';
}

/**
 * "This team has no server yet" (U06): the one notice on Projects, New
 * project and Get started when a team has nowhere to deploy. A ghost server
 * (the `unknown` silhouette on a dashed stage) beside one sentence and the
 * fix: Add a server for people who may, else who to ask. A server waiting
 * for approval is named instead, with the way to approve it.
 */
export function NoServerNotice({
    readiness,
    className,
}: {
    readiness: Readiness;
    className?: string;
}) {
    const waiting = readiness.waitingForApproval > 0;
    const title = waiting
        ? readiness.waitingForApproval === 1
            ? 'A server is waiting for approval'
            : `${readiness.waitingForApproval} servers are waiting for approval`
        : 'This team has no server yet';
    const line = waiting
        ? readiness.canAddServer
            ? 'Approve it on the Servers page, then deploy here.'
            : 'An owner of this team approves it, then you can deploy here.'
        : readiness.canAddServer
          ? 'Apps run on your own servers. Add one with a single command, then deploy here.'
          : 'Apps run on the team’s own servers. Ask an owner of this team to add one.';

    return (
        <section
            aria-label={title}
            className={cn(
                'flex flex-col items-start gap-4 overflow-hidden rounded-[14px] border bg-card shadow-card sm:flex-row sm:items-center',
                className,
            )}
        >
            <span
                aria-hidden="true"
                className="flex h-[112px] w-full shrink-0 items-center justify-center border-b border-dashed bg-recessed sm:h-auto sm:min-h-[112px] sm:w-[168px] sm:self-stretch sm:border-r sm:border-b-0"
            >
                <DeviceImage
                    device={waiting ? 'cloud' : 'unknown'}
                    status={waiting ? 'pending' : 'online'}
                    size={148}
                />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1 px-5 sm:px-0 sm:py-5">
                <h2 className="type-heading">{title}</h2>
                <p className="max-w-[60ch] type-body text-muted-foreground">
                    {line}
                </p>
            </div>
            {readiness.canAddServer && (
                <div className="shrink-0 px-5 pb-5 sm:py-5 sm:pr-5 sm:pl-0">
                    {waiting ? (
                        <Button asChild variant="outline">
                            <Link href={serversIndex()}>
                                Open Servers
                                <ArrowRight aria-hidden="true" />
                            </Link>
                        </Button>
                    ) : (
                        <Button asChild>
                            <Link href={serversCreate()}>
                                <Plus aria-hidden="true" />
                                Add a server
                            </Link>
                        </Button>
                    )}
                </div>
            )}
        </section>
    );
}
