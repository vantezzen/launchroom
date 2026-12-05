import { cn } from '@/lib/utils';

/** A quiet placeholder block: no shimmer, it fades in after 300 ms (design-system §8). */
function Block({ className }: { className?: string }) {
    return <div className={cn('rounded-md bg-hover', className)} />;
}

/**
 * The service panel while a tab's code or data loads (U13): the shape of
 * the tab, so the panel never goes blank. Settings shows its sidebar and
 * rows; the other tabs a card and a list.
 */
export function PanelTabSkeleton({ tab }: { tab: string }) {
    return (
        <div
            role="status"
            aria-busy="true"
            className="animate-skeleton-in"
            data-testid="panel-tab-skeleton"
        >
            <span className="sr-only">Loading</span>
            {tab === 'settings' ? <SettingsShape /> : <TabShape />}
        </div>
    );
}

function SettingsShape() {
    return (
        <div className="@container/settings">
            <div className="flex flex-col gap-6 @3xl/settings:grid @3xl/settings:grid-cols-[208px_minmax(0,1fr)] @3xl/settings:gap-10">
                <div className="hidden flex-col gap-2 @3xl/settings:flex">
                    {[80, 64, 72, 56, 68, 60].map((width) => (
                        <div key={width} style={{ width: `${width}%` }}>
                            <Block className="h-7" />
                        </div>
                    ))}
                </div>
                <div className="flex max-w-[760px] flex-col gap-3.5">
                    <Block className="h-6 w-40" />
                    <div className="flex flex-col rounded-xl border bg-card">
                        {[0, 1, 2, 3].map((row) => (
                            <div
                                key={row}
                                className="flex items-center justify-between gap-6 border-b px-5 py-4 last:border-b-0"
                            >
                                <div className="flex flex-1 flex-col gap-2">
                                    <Block className="h-4 w-32" />
                                    <Block className="h-3 w-56 max-w-full" />
                                </div>
                                <Block className="h-8 w-28" />
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}

function TabShape() {
    return (
        <div className="flex flex-col gap-8">
            <Block className="h-[104px] w-full rounded-xl" />
            <div className="flex flex-col gap-3.5">
                <Block className="h-5 w-40" />
                <div className="flex flex-col rounded-xl border bg-card">
                    {[0, 1, 2].map((row) => (
                        <div
                            key={row}
                            className="flex items-center gap-3 border-b px-4 py-3.5 last:border-b-0"
                        >
                            <Block className="size-5 rounded-full" />
                            <Block className="h-4 flex-1" />
                            <Block className="h-4 w-16" />
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
