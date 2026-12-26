import { Link } from '@inertiajs/react';
import { StatusIcon } from '@/components/status';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { move } from '@/routes/servers';

function percent(value: number): string {
    return value < 10 ? `${value.toFixed(1)}%` : `${Math.round(value)}%`;
}

/**
 * "Other customers on this host take 22% of its CPU" (D168, docs/15 §2.6):
 * the one server notice for sustained CPU steal (an hour at 10% or more),
 * with what to do. Nothing renders below the threshold.
 */
export function CpuStealNotice({
    serverId,
    serverName,
    steal,
    canMove,
}: {
    serverId: string;
    serverName: string;
    steal: App.Data.Servers.HostStealData | null | undefined;
    /** People who may change the server get "Move services". */
    canMove: boolean;
}) {
    if (!steal?.sustained || steal.stealPct === null) {
        return null;
    }

    return (
        <section
            aria-labelledby="cpu-steal-notice"
            className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card sm:flex-row sm:items-start"
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg border bg-background">
                <StatusIcon state="warning" className="size-4" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h2 id="cpu-steal-notice" className="type-label">
                    Other customers on this host take {percent(steal.stealPct)}{' '}
                    of {serverName}’s CPU
                </h2>
                <p className="max-w-[65ch] type-small text-muted-foreground">
                    The machine behind this server is shared, and over the last
                    hour its other guests used CPU time this server needed. Apps
                    run slower than the plan promises. Ask the provider to move
                    the server to a less busy host, or move your services to
                    another server.
                </p>
                <div className="pt-1">
                    <LearnMore
                        className="type-small"
                        page="servers/server-performance#cpu-taken-by-other-customers"
                    >
                        What this means
                    </LearnMore>
                </div>
            </div>
            {canMove && (
                <div className="flex shrink-0 items-center gap-2">
                    <Button asChild variant="outline" size="sm">
                        <Link href={move(serverId)}>Move services</Link>
                    </Button>
                </div>
            )}
        </section>
    );
}
