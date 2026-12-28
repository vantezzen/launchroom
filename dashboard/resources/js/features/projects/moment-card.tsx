import { X } from 'lucide-react';
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { Button } from '@/components/ui/button';
import { useCoversCanvas } from '@/features/canvas/canvas-card';
import { cn } from '@/lib/utils';

export type MomentPlacement = 'canvas' | 'inline';

/**
 * The card at the canvas's top right that follows a first deployment from
 * its first step to "Site is live" (D166, D185). Never blocks: it takes no
 * focus, closes with ✕ or Esc, and on phones it scrolls with the list.
 */
export function MomentCard({
    labelledBy,
    onClose,
    placement = 'canvas',
    className,
    children,
}: {
    labelledBy: string;
    onClose: () => void;
    placement?: MomentPlacement;
    className?: string;
    children: ReactNode;
}) {
    useCoversCanvas(placement === 'canvas');

    // Esc closes it, unless something on top (a dialog, a menu) takes Esc.
    useEffect(() => {
        if (placement !== 'canvas') {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (
                event.key !== 'Escape' ||
                event.defaultPrevented ||
                document.querySelector(
                    '[role="dialog"], [role="menu"], [role="listbox"]',
                )
            ) {
                return;
            }

            onClose();
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [placement, onClose]);

    return (
        <aside
            aria-labelledby={labelledBy}
            className={cn(
                // shrink-0: the phone list is a scrolling flex column,
                // which would squeeze the card and clip its end.
                'flex shrink-0 flex-col rounded-2xl border bg-card',
                placement === 'canvas'
                    ? 'pointer-events-auto absolute top-4 right-4 z-20 max-h-[calc(100%-2rem)] w-[380px] max-w-[calc(100%-2rem)] overflow-x-hidden overflow-y-auto shadow-float'
                    : 'overflow-hidden shadow-card',
                'motion-safe:animate-in motion-safe:duration-slow motion-safe:ease-enter motion-safe:fade-in-0 motion-safe:slide-in-from-top-2',
                className,
            )}
        >
            {children}
        </aside>
    );
}

/** Title with its mark, a line under it, and ✕ (after `action`). */
export function MomentHeader({
    id,
    icon,
    title,
    description,
    action,
    onClose,
}: {
    id: string;
    icon?: ReactNode;
    title: string;
    description: ReactNode;
    action?: ReactNode;
    onClose: () => void;
}) {
    return (
        <header className="flex items-start gap-3">
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <h2 id={id} className="flex items-center gap-2 type-heading">
                    {icon}
                    {title}
                </h2>
                <p className="truncate type-small text-muted-foreground tabular-nums">
                    {description}
                </p>
            </div>
            <div className="-mt-1 -mr-2 flex shrink-0 items-center gap-1">
                {action}
                <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Close"
                    title="Close (Esc)"
                    onClick={onClose}
                    className="text-muted-foreground"
                >
                    <X aria-hidden="true" />
                </Button>
            </div>
        </header>
    );
}

/** The address with copy; a link once something answers there. */
export function MomentAddress({
    host,
    linked,
}: {
    host: string;
    linked: boolean;
}) {
    const url = `https://${host}`;

    return (
        <div className="flex min-h-9 min-w-0 flex-1 items-center gap-2 rounded-[10px] border bg-(--recessed) py-1 pr-1 pl-3">
            {linked ? (
                <a
                    href={url}
                    target="_blank"
                    rel="noreferrer"
                    className="min-w-0 flex-1 rounded-sm type-mono-small break-words text-foreground underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <BreakableHost host={host} />
                </a>
            ) : (
                <span className="min-w-0 flex-1 type-mono-small break-words text-muted-foreground">
                    <BreakableHost host={host} />
                </span>
            )}
            <CopyButton value={url} label="address" size="xs" />
        </div>
    );
}

/** Wraps after the name, so the zone stays in one piece. */
function BreakableHost({ host }: { host: string }) {
    const at = host.indexOf('.') + 1;

    return (
        <>
            {host.slice(0, at)}
            <wbr />
            {host.slice(at)}
        </>
    );
}
