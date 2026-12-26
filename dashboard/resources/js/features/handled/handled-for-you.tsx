import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { HandledView } from './handled-view';
import { SystemsBadge } from './systems-badge';
import {
    SystemStatusNudges,
    useHandledView,
    useSystemStatus,
} from './use-system-status';

const PARAM = 'handled';

function urlWantsIt(): boolean {
    return (
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).has(PARAM)
    );
}

/**
 * `?handled=1` on a team page opens the view (`/handled` redirects to it
 * over Projects): linkable, never opened by launchroom itself.
 */
function useHandledParam(): [boolean, (open: boolean) => void] {
    const [open, setOpen] = useState(urlWantsIt);

    useEffect(() => {
        const sync = () => setOpen(urlWantsIt());

        document.addEventListener('inertia:navigate', sync);

        return () => document.removeEventListener('inertia:navigate', sync);
    }, []);

    const change = (next: boolean) => {
        setOpen(next);

        const url = new URL(window.location.href);

        if (next) {
            url.searchParams.set(PARAM, '1');
        } else {
            url.searchParams.delete(PARAM);
        }

        window.history.replaceState(window.history.state, '', url);
    };

    return [open, change];
}

function Loading() {
    return (
        <div
            className="flex animate-skeleton-in flex-col gap-8"
            aria-busy="true"
            aria-label="Loading"
        >
            <div className="flex items-start gap-4">
                <span className="size-12 rounded-xl bg-hover" />
                <div className="flex flex-1 flex-col gap-2 pt-1">
                    <span className="h-7 w-56 rounded-md bg-hover" />
                    <span className="h-4 w-72 max-w-full rounded-md bg-hover" />
                </div>
            </div>
            <span className="h-56 rounded-xl border bg-recessed" />
            <span className="h-72 rounded-xl border bg-card" />
        </div>
    );
}

/**
 * The systems badge and the Handled for you dialog (D167), mounted once by
 * the team layout at the right of the top bar. Esc or a link inside closes
 * it; it never opens by itself.
 */
export function HandledForYou() {
    const [open, setOpen] = useHandledParam();
    const status = useSystemStatus();
    const view = useHandledView(open);

    // A team without an approved server has nothing to be ok about: no badge.
    const badge =
        status.data && status.data.state !== 'empty' ? status.data : null;

    return (
        <>
            <SystemStatusNudges />
            <DialogPrimitive.Root open={open} onOpenChange={setOpen}>
                {badge && (
                    <DialogPrimitive.Trigger asChild>
                        <SystemsBadge status={badge} />
                    </DialogPrimitive.Trigger>
                )}
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/30 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0 dark:bg-black/60" />
                    <DialogPrimitive.Content
                        aria-describedby={undefined}
                        className="fixed inset-0 z-50 flex flex-col overflow-hidden bg-background shadow-float outline-none data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:duration-slow data-[state=open]:ease-enter data-[state=open]:fade-in-0 sm:inset-auto sm:top-[50%] sm:left-[50%] sm:max-h-[min(880px,calc(100dvh-48px))] sm:w-[calc(100vw-48px)] sm:max-w-[840px] sm:translate-x-[-50%] sm:translate-y-[-50%] sm:rounded-2xl sm:border sm:data-[state=closed]:zoom-out-[.98] sm:data-[state=open]:zoom-in-[.98]"
                    >
                        <div className="flex h-12 shrink-0 items-center justify-between gap-3 border-b px-4 sm:px-6">
                            <p className="type-label text-muted-foreground">
                                Handled for you
                            </p>
                            <DialogPrimitive.Close asChild>
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    className="-mr-2 text-muted-foreground max-sm:size-11"
                                >
                                    <X aria-hidden="true" />
                                    <span className="sr-only">Close</span>
                                </Button>
                            </DialogPrimitive.Close>
                        </div>
                        <div className="min-h-0 flex-1 overflow-y-auto px-4 pt-6 pb-10 sm:px-8 sm:pt-8">
                            {view.data ? (
                                <HandledView
                                    view={view.data}
                                    Title={DialogPrimitive.Title}
                                />
                            ) : view.isError ? (
                                <div className="flex flex-col items-start gap-3">
                                    <DialogPrimitive.Title className="type-heading">
                                        Handled for you
                                    </DialogPrimitive.Title>
                                    <p className="type-body text-muted-foreground">
                                        This didn’t load. Try again in a moment.
                                    </p>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => void view.refetch()}
                                    >
                                        Try again
                                    </Button>
                                </div>
                            ) : (
                                <>
                                    <DialogPrimitive.Title className="sr-only">
                                        Handled for you
                                    </DialogPrimitive.Title>
                                    <Loading />
                                </>
                            )}
                        </div>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>
        </>
    );
}
