import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import services from '@/routes/projects/services';

type PanelTab = { id: App.Enums.ServicePanelTab; label: string };

/**
 * The panel's tabs for this service, in order (docs/08 §2, D121):
 * Deployments, Logs, Variables, then Commands, Console and Data with their
 * permission, Settings last.
 */
export function panelTabs(
    panel: Pick<
        App.Data.Canvas.ServicePanelData,
        'canCommands' | 'canConsole' | 'canData'
    >,
    kind?: App.Enums.ServiceKind,
): { id: App.Enums.ServicePanelTab; label: string }[] {
    // An external service runs elsewhere (D159): no deployments or logs.
    if (kind === 'external') {
        return [
            { id: 'settings', label: 'Settings' },
            { id: 'variables', label: 'Variables' },
        ];
    }

    return [
        { id: 'deployments', label: 'Deployments' },
        { id: 'logs', label: 'Logs' },
        { id: 'variables', label: 'Variables' },
        ...(panel.canCommands
            ? [{ id: 'commands' as const, label: 'Commands' }]
            : []),
        ...(panel.canConsole
            ? [{ id: 'console' as const, label: 'Console' }]
            : []),
        ...(panel.canData ? [{ id: 'data' as const, label: 'Data' }] : []),
        { id: 'settings', label: 'Settings' },
    ];
}

/** Which ends of a scrolled row have more tabs past them. */
export type Overflow = { start: boolean; end: boolean };

export function overflowOf(
    scrollLeft: number,
    clientWidth: number,
    scrollWidth: number,
): Overflow {
    // A pixel of slack: zoomed layouts round widths.
    return {
        start: scrollLeft > 1,
        end: scrollLeft + clientWidth < scrollWidth - 1,
    };
}

/**
 * The left edge to scroll to so `tab` is fully visible inside a row of
 * `rowWidth`, with `margin` of room on the side it came from; null when
 * it already is.
 */
export function scrollToReveal(
    tab: { left: number; width: number },
    row: { scrollLeft: number; width: number },
    margin = 24,
): number | null {
    if (tab.left - margin < row.scrollLeft) {
        return Math.max(0, tab.left - margin);
    }

    if (tab.left + tab.width + margin > row.scrollLeft + row.width) {
        return tab.left + tab.width + margin - row.width;
    }

    return null;
}

const FADE = {
    none: undefined,
    end: 'linear-gradient(to right, black calc(100% - 32px), transparent)',
    start: 'linear-gradient(to right, transparent, black 32px)',
    both: 'linear-gradient(to right, transparent, black 32px, black calc(100% - 32px), transparent)',
} as const;

/**
 * The service panel's tab row (docs/08 §2, D121). On a narrow panel the
 * row scrolls sideways: an edge fades where more tabs sit past it, and
 * the open tab scrolls into view, so "Settings" is never cut to "Setti"
 * without a cue.
 */
export function PanelTabs({
    label,
    tabs,
    current,
    hrefFor,
    onSelectTab,
}: {
    label: string;
    tabs: PanelTab[];
    current: App.Enums.ServicePanelTab;
    hrefFor: (
        tab: App.Enums.ServicePanelTab,
    ) => ReturnType<typeof services.show>;
    onSelectTab?: (tab: string, href?: string) => void;
}) {
    const row = useRef<HTMLElement>(null);
    const [overflow, setOverflow] = useState<Overflow>({
        start: false,
        end: false,
    });

    useEffect(() => {
        const element = row.current;

        if (!element) {
            return;
        }

        const measure = () =>
            setOverflow((previous) => {
                const next = overflowOf(
                    element.scrollLeft,
                    element.clientWidth,
                    element.scrollWidth,
                );

                return previous.start === next.start &&
                    previous.end === next.end
                    ? previous
                    : next;
            });
        measure();
        element.addEventListener('scroll', measure, { passive: true });
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => {
            element.removeEventListener('scroll', measure);
            observer.disconnect();
        };
    }, []);

    useEffect(() => {
        const reveal = () => {
            const element = row.current;
            const active = element?.querySelector<HTMLElement>(
                '[aria-current="page"]',
            );

            if (!element || !active) {
                return;
            }

            const left = scrollToReveal(
                { left: active.offsetLeft, width: active.offsetWidth },
                { scrollLeft: element.scrollLeft, width: element.clientWidth },
            );

            if (left !== null) {
                element.scrollTo({ left, behavior: 'auto' });
            }
        };
        reveal();
        // Tab widths change once the web font arrives: measure again then.
        let cancelled = false;
        void document.fonts?.ready.then(() => !cancelled && reveal());

        return () => {
            cancelled = true;
        };
    }, [current]);

    const fade =
        overflow.start && overflow.end
            ? FADE.both
            : overflow.start
              ? FADE.start
              : overflow.end
                ? FADE.end
                : FADE.none;

    return (
        <nav
            ref={row}
            aria-label={label}
            style={{ maskImage: fade, WebkitMaskImage: fade }}
            className="-mb-px flex [scrollbar-width:none] gap-5 overflow-x-auto [&::-webkit-scrollbar]:hidden"
        >
            {tabs.map((tab) => (
                <Link
                    key={tab.id}
                    href={hrefFor(tab.id)}
                    only={['panel']}
                    preserveState
                    preserveScroll
                    onClick={(event) => {
                        if (
                            !onSelectTab ||
                            event.button !== 0 ||
                            event.metaKey ||
                            event.ctrlKey ||
                            event.shiftKey ||
                            event.altKey
                        ) {
                            return;
                        }

                        event.preventDefault();
                        onSelectTab(
                            tab.id,
                            event.currentTarget.getAttribute('href') ??
                                undefined,
                        );
                    }}
                    aria-current={current === tab.id ? 'page' : undefined}
                    className={cn(
                        'shrink-0 border-b-2 pb-2.5 type-label transition-colors duration-fast focus-visible:text-foreground focus-visible:outline-none',
                        current === tab.id
                            ? 'border-foreground text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground',
                    )}
                >
                    {tab.label}
                </Link>
            ))}
        </nav>
    );
}
