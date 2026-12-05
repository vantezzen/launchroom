import { Link } from '@inertiajs/react';
import { Globe } from 'lucide-react';
import { useState } from 'react';
import { LearnMore } from '@/components/patterns/learn-more';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { ErrorDetails } from '@/features/servers/error-details';
import { meshProblem, storageProblem } from '@/features/servers/problems';
import { edit as networkSettings } from '@/routes/network-settings';

/**
 * Network problems on the Servers page (U36): one amber row under the
 * server cards with the count and "Open network", the sentences behind
 * "Show". All public traffic entering through one server isn't a problem:
 * that is the calm `TrafficEntry` line, never a warning.
 */
export function NetworkIssues({
    mesh,
    edgeOverview,
    canManageIngress,
}: {
    mesh: App.Data.Servers.MeshOverviewData;
    edgeOverview?: App.Data.Ingress.EdgeOverviewData;
    canManageIngress: boolean;
}) {
    const [open, setOpen] = useState(false);
    const items: {
        key: string;
        text: string;
        detail: string;
        raw?: string | null;
    }[] = [];

    if (edgeOverview && edgeOverview.degradedStorage.length > 0) {
        const problem = storageProblem(edgeOverview.degradedStorage);
        items.push({
            key: 'storage',
            text: problem.title,
            detail: problem.detail,
        });
    }

    if (mesh.canManage && mesh.error !== null) {
        items.push({
            key: 'mesh',
            text: meshProblem.title,
            detail: meshProblem.detail,
            raw: mesh.error,
        });
    }

    if (items.length === 0) {
        return null;
    }

    const single = items.length === 1;

    return (
        <section
            aria-labelledby="network-issues"
            className="overflow-hidden rounded-xl border bg-card"
        >
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3.5">
                <StatusIcon state="warning" />
                <h2
                    id="network-issues"
                    className="min-w-0 flex-1 type-body font-medium"
                >
                    {single ? items[0].text : `${items.length} network issues`}
                </h2>
                <span className="flex items-center gap-1">
                    <Button
                        size="sm"
                        variant="ghost"
                        aria-expanded={open}
                        onClick={() => setOpen((value) => !value)}
                    >
                        {open ? 'Hide' : 'Show'}
                    </Button>
                    {canManageIngress && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={networkSettings()}>Open network</Link>
                        </Button>
                    )}
                </span>
            </div>
            {open && (
                <ul className="flex flex-col divide-y border-t">
                    {items.map((item) => (
                        <li
                            key={item.key}
                            className="flex min-w-0 flex-col gap-0.5 py-3 pr-5 pl-[52px]"
                        >
                            {!single && (
                                <span className="type-label text-foreground">
                                    {item.text}
                                </span>
                            )}
                            <span className="type-small text-muted-foreground">
                                {item.detail}
                            </span>
                            <ErrorDetails text={item.raw} className="mt-1.5" />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/**
 * "All public traffic enters through server-1." (D119, design-system
 * §3.3): a calm line on the Servers page while one server takes all public
 * traffic and another could share it. Neutral, with the way to share it.
 */
export function TrafficEntry({
    edgeOverview,
    servers,
}: {
    edgeOverview?: App.Data.Ingress.EdgeOverviewData;
    servers: App.Data.Servers.ServerData[];
}) {
    const edge = servers.find((server) => server.roles.includes('edge'));

    if (!edgeOverview?.singlePointOfFailure || edge === undefined) {
        return null;
    }

    return (
        <p className="flex flex-wrap items-center gap-x-2 gap-y-1 type-small text-muted-foreground">
            <Globe aria-hidden="true" className="size-3.5 shrink-0" />
            <span>
                All public traffic enters through{' '}
                <span className="text-foreground">{edge.name}</span>. To share
                it, turn on Serve traffic on a second server with a public
                address.
            </span>
            <LearnMore href={edgeOverview.guideUrl} />
        </p>
    );
}
