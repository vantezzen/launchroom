import { Link } from '@inertiajs/react';
import { CircleX, ScrollText, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { useNow } from '@/hooks/use-now';
import { cn } from '@/lib/utils';
import { index as serversIndex } from '@/routes/servers';
import { show as showStorage } from '@/routes/storage';
import { serviceWhy } from './why';

/**
 * "See why" for a service that needs attention (D118, docs/08 §23): the cause in
 * a sentence, its one fix (Start, Restart, Wake anyway), then the logs.
 * The panel's Deployments tab shows it on top; every "See why" that isn't
 * about a failed deploy lands here.
 */
export function ServiceWhyCard({
    status,
    name,
    remedy = null,
    logsHref = null,
}: {
    status: App.Data.Canvas.NodeStatusData;
    name: string;
    /** The status's fix as a button (RemedyButton), for people who may deploy. */
    remedy?: ReactNode;
    logsHref?: string | null;
}) {
    const now = useNow(true, 60_000);
    const why = serviceWhy(status, name, now);

    if (why === null) {
        return null;
    }

    const failed = status.state === 'failed';
    const Icon = failed ? CircleX : TriangleAlert;

    return (
        <section
            role="status"
            aria-labelledby="service-why"
            className="flex gap-3.5 rounded-xl border bg-card p-4 shadow-card"
        >
            <span
                className={cn(
                    'flex size-8 shrink-0 items-center justify-center rounded-full',
                    failed
                        ? 'bg-status-error-soft text-status-error'
                        : 'bg-status-progress-soft text-status-progress',
                )}
            >
                <Icon aria-hidden="true" className="size-4" />
                <span className="sr-only">
                    {failed ? 'Problem: ' : 'Needs attention: '}
                </span>
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-2.5">
                <div className="flex flex-col gap-1">
                    <h3 id="service-why" className="type-heading">
                        {why.title}
                    </h3>
                    <p className="max-w-[65ch] type-body text-muted-foreground">
                        {why.sentence}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {remedy}
                    {status.storageId && (
                        <Button variant="outline" size="sm" asChild>
                            <Link href={showStorage(status.storageId).url}>
                                Open storage
                            </Link>
                        </Button>
                    )}
                    {why.server && (
                        <Button variant="outline" size="sm" asChild>
                            <Link href={serversIndex().url}>Open servers</Link>
                        </Button>
                    )}
                    {logsHref && (
                        <Button variant="ghost" size="sm" asChild>
                            <Link href={logsHref}>
                                <ScrollText aria-hidden="true" />
                                View logs
                            </Link>
                        </Button>
                    )}
                </div>
            </div>
        </section>
    );
}
