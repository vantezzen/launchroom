import { Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { Fragment, createContext, useContext, useState } from 'react';
import type { ReactNode } from 'react';
import { createPortal } from 'react-dom';
import AppLogoIcon from '@/components/app-logo-icon';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem } from '@/types';

type Slot = {
    node: HTMLElement | null;
    setNode: (node: HTMLElement | null) => void;
};

const TopBarSlotContext = createContext<Slot | null>(null);

/**
 * Lives in the persistent layouts: lets a page put its secondary actions
 * into the top bar with `<TopBarActions>` (design-system §4.1).
 */
export function TopBarSlotProvider({ children }: { children: ReactNode }) {
    const [node, setNode] = useState<HTMLElement | null>(null);

    return (
        <TopBarSlotContext.Provider value={{ node, setNode }}>
            {children}
        </TopBarSlotContext.Provider>
    );
}

/**
 * Page-level secondary actions, rendered at the right of the top bar.
 * Primary actions stay in the `PageHeader`.
 */
export function TopBarActions({ children }: { children: ReactNode }) {
    const slot = useContext(TopBarSlotContext);

    if (!slot?.node) {
        return null;
    }

    return createPortal(children, slot.node);
}

type TopBarProps = {
    /** Left side: breadcrumb (team pages) or switchers + tabs (project pages). */
    children?: ReactNode;
    /** Right side, before the page's `<TopBarActions>`. */
    actions?: ReactNode;
    /** The far right, after the page's actions (the systems badge, D167). */
    trailing?: ReactNode;
    /** Rendered under the bar (e.g. "auto-deploy paused"). */
    below?: ReactNode;
    className?: string;
};

/**
 * Phones: the launchroom mark opens the navigation sheet, so the bar
 * reads like an app bar instead of a bare toggle icon.
 */
function PhoneMenuButton() {
    const { toggleSidebar } = useSidebar();

    return (
        <button
            type="button"
            onClick={toggleSidebar}
            aria-label="Open navigation"
            className="-ml-2 flex size-11 shrink-0 items-center justify-center rounded-md text-foreground transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none md:hidden"
        >
            <AppLogoIcon className="size-7" />
        </button>
    );
}

/**
 * One top bar for every page (design-system §4.1): 52 px, hairline bottom
 * border, `px-6` (16 px on phones). It never animates on page changes.
 * On phones the mark opens the navigation sheet; search is in the
 * bottom bar (PhoneNav).
 */
export function TopBar({
    children,
    actions,
    trailing,
    below,
    className,
}: TopBarProps) {
    const slot = useContext(TopBarSlotContext);

    return (
        <header
            data-slot="top-bar"
            className={cn(
                'flex shrink-0 flex-col border-b bg-background [view-transition-name:lr-top-bar] md:rounded-t-xl',
                className,
            )}
        >
            <div className="group/top-bar @container flex h-[52px] min-w-0 items-center gap-2 px-4 sm:px-6">
                <PhoneMenuButton />
                <SidebarTrigger className="-ml-1.5 hidden shrink-0 text-muted-foreground md:inline-flex" />
                <div className="flex min-w-0 flex-1 items-center gap-2">
                    {children}
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    {actions}
                    <div
                        ref={slot?.setNode}
                        className="flex items-center gap-2 empty:hidden"
                    />
                    {trailing}
                </div>
            </div>
            {below}
        </header>
    );
}

/**
 * Breadcrumb for team pages: `Servers / fra-1`. The last item is the page.
 * Phones (below md, where the bottom bar shows) get an app bar instead:
 * the page's name, and on a page inside another one a back link to its
 * parent ("‹ Servers").
 */
export function TopBarBreadcrumbs({
    breadcrumbs,
}: {
    breadcrumbs: BreadcrumbItem[];
}) {
    if (breadcrumbs.length === 0) {
        return null;
    }

    return (
        <>
            <PhoneTitle breadcrumbs={breadcrumbs} />
            <nav aria-label="Breadcrumb" className="hidden min-w-0 md:block">
                <ol className="flex min-w-0 items-center gap-1.5 type-label">
                    {breadcrumbs.map((item, index) => {
                        const last = index === breadcrumbs.length - 1;

                        return (
                            <Fragment key={index}>
                                <li className="min-w-0 truncate">
                                    {last ? (
                                        <span
                                            aria-current="page"
                                            className="text-foreground"
                                        >
                                            {item.title}
                                        </span>
                                    ) : (
                                        <Link
                                            href={item.href}
                                            className="rounded-sm text-muted-foreground transition-colors duration-fast hover:text-foreground"
                                        >
                                            {item.title}
                                        </Link>
                                    )}
                                </li>
                                {!last && (
                                    <li
                                        aria-hidden="true"
                                        className="text-faint"
                                    >
                                        /
                                    </li>
                                )}
                            </Fragment>
                        );
                    })}
                </ol>
            </nav>
        </>
    );
}

/**
 * The phone app bar's middle (U41): back to the parent page when there is
 * one, then the current page's name.
 */
function PhoneTitle({ breadcrumbs }: { breadcrumbs: BreadcrumbItem[] }) {
    const current = breadcrumbs[breadcrumbs.length - 1];
    const parent =
        breadcrumbs.length > 1 ? breadcrumbs[breadcrumbs.length - 2] : null;

    return (
        <div className="flex min-w-0 items-center gap-1 md:hidden">
            {parent && (
                <Link
                    href={parent.href}
                    aria-label={`Back to ${parent.title}`}
                    className="-ml-1 flex h-11 shrink-0 items-center gap-0.5 rounded-md pr-1.5 pl-0.5 type-label text-muted-foreground transition-colors duration-fast hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                >
                    <ChevronLeft aria-hidden="true" className="size-5" />
                    <span className="max-w-[9rem] truncate" aria-hidden="true">
                        {parent.title}
                    </span>
                </Link>
            )}
            {parent && (
                <span aria-hidden="true" className="text-faint">
                    /
                </span>
            )}
            <p
                aria-current="page"
                className="min-w-0 truncate pl-1 type-label text-foreground"
            >
                {current.title}
            </p>
        </div>
    );
}
