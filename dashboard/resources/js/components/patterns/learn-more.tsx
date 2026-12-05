import { usePage } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** A user docs page: the `docsUrl` prop (config launchroom.docs_url) plus the path. */
export function docsHref(base: string, page: string): string {
    return `${base.replace(/\/+$/, '')}/${page.replace(/^\/+/, '')}`;
}

/**
 * Public user docs ("Learn more" targets, docs/21): pages by path, anchors
 * included: `const docs = useDocsUrl(); docs('servers/home-machines')`.
 */
export function useDocsUrl(): (page: string) => string {
    const base = usePage().props.docsUrl;

    return (page: string) => docsHref(base, page);
}

type LearnMoreProps = {
    children?: ReactNode;
    className?: string;
} & (
    | {
          /** A docs page by path, with an optional anchor: `troubleshooting/builds#memory`. */
          page: string;
          href?: never;
      }
    | {
          /** Any other URL (a guide the server already resolved). */
          href: string;
          page?: never;
      }
);

/**
 * "Learn more ↗" (design-system §13.3): where an explanation longer than
 * one sentence goes. Opens the user docs in a new tab, so the screen
 * someone is stuck on stays open:
 *
 *     <LearnMore page="troubleshooting/builds#memory" />
 *     <LearnMore page="projects/variables">How variables work</LearnMore>
 */
export function LearnMore({ page, href, children, className }: LearnMoreProps) {
    const docs = useDocsUrl();

    return (
        <a
            href={page !== undefined ? docs(page) : href}
            target="_blank"
            rel="noreferrer"
            className={cn(
                'inline-flex items-center gap-0.5 rounded-sm text-signal underline decoration-signal/40 underline-offset-4 transition-colors duration-fast hover:decoration-signal focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none',
                className,
            )}
        >
            {children ?? 'Learn more'}
            <ArrowUpRight className="size-3.5 shrink-0" aria-hidden="true" />
            <span className="sr-only"> (opens in a new tab)</span>
        </a>
    );
}
