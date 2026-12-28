import { Link } from '@inertiajs/react';
import { ArrowUpRight, Globe } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { edit as gitSettings } from '@/routes/git';
import { GitHubMark } from './start-field';

type Template = App.Data.Templates.TemplateSummaryData;

const FRAME = 'overflow-hidden rounded-[14px] border bg-card shadow-card';
const CARD = cn(
    FRAME,
    'group relative flex text-left transition-[border-color,box-shadow] duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
);
const STAGE = 'flex h-[140px] items-center justify-center border-b bg-recessed';
const LINK =
    'inline-flex items-center gap-1 rounded-sm type-label text-foreground underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

/** Nothing connected yet: the way to the person's own repositories. */
export function GitHubCard({
    canConnect,
    onConnect,
}: {
    canConnect: boolean;
    onConnect: () => void;
}) {
    return (
        <article className={cn(FRAME, 'flex flex-col')}>
            <span aria-hidden="true" className={STAGE}>
                <Logo kind="github" size={44} decorative />
                <Connected wide>
                    <Logo kind="git" size={32} decorative />
                </Connected>
                <Connected wide>
                    <span className="flex size-11 items-center justify-center rounded-[11px] border bg-card">
                        <Globe className="size-5" />
                    </span>
                </Connected>
            </span>
            <CardText title="Your GitHub repositories">
                Private repositories, a deploy on every push and previews for
                pull requests.
            </CardText>
            {canConnect ? (
                <CardActions>
                    <Button type="button" onClick={onConnect}>
                        <GitHubMark />
                        Connect GitHub
                    </Button>
                    <Link href={gitSettings()} className={LINK}>
                        Other git servers
                    </Link>
                </CardActions>
            ) : (
                <p className="px-5 pb-5 type-small text-muted-foreground">
                    An owner or admin of the team connects it.
                </p>
            )}
        </article>
    );
}

/** A repository everybody can deploy to see how it works. */
export function ExampleCard({
    url,
    state,
    onUse,
}: {
    url: string;
    state: 'idle' | 'busy' | 'failed';
    onUse: () => void;
}) {
    return (
        <article className={cn(FRAME, 'flex flex-col')}>
            <span aria-hidden="true" className={STAGE}>
                <span className="flex w-[168px] flex-col overflow-hidden rounded-[9px] border bg-card shadow-card">
                    <span className="flex items-center gap-1 border-b px-2 py-1.5">
                        <span className="size-1.5 rounded-full bg-border-strong" />
                        <span className="size-1.5 rounded-full bg-border-strong" />
                        <span className="size-1.5 rounded-full bg-border-strong" />
                        <span className="ml-1.5 h-1.5 flex-1 rounded-full bg-hover" />
                    </span>
                    <span className="flex flex-col gap-1.5 px-3 py-3">
                        <span className="h-2 w-3/4 rounded-full bg-foreground/80" />
                        <span className="h-1.5 w-full rounded-full bg-border-strong" />
                        <span className="mt-1.5 h-3 w-12 rounded-[4px] bg-foreground/80" />
                    </span>
                </span>
            </span>
            <CardText title="Example website">
                A small public website to try your first deploy. No GitHub
                account needed.
            </CardText>
            <CardActions>
                <Button
                    type="button"
                    variant="outline"
                    disabled={state === 'busy'}
                    onClick={onUse}
                >
                    {state === 'busy' && <Spinner />}
                    Use the example
                </Button>
                <a href={url} target="_blank" rel="noreferrer" className={LINK}>
                    View the code
                    <ArrowUpRight aria-hidden="true" className="size-3.5" />
                </a>
            </CardActions>
            {state === 'failed' && (
                <p
                    role="alert"
                    className="-mt-1.5 flex items-start gap-2 px-5 pb-5 type-small"
                >
                    <span className="flex h-4 shrink-0 items-center">
                        <StatusIcon state="warning" />
                    </span>
                    The example isn’t available right now. Paste another public
                    git URL or use a template.
                </p>
            )}
        </article>
    );
}

function CardText({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-1 flex-col gap-1.5 px-5 pt-[18px]">
            <h2 className="type-heading">{title}</h2>
            <p className="type-body text-muted-foreground">{children}</p>
        </div>
    );
}

function CardActions({ children }: { children: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 pt-4 pb-5">
            {children}
        </div>
    );
}

/** Another source as a tile with a mark, its name and a few words. */
export function SourceCard({
    media,
    title,
    line,
    href,
    onClick,
}: {
    media: ReactNode;
    title: string;
    line: string;
} & (
    | { href: ComponentProps<typeof Link>['href']; onClick?: undefined }
    | { href?: undefined; onClick: () => void }
)) {
    const className = cn(CARD, 'w-full items-center gap-3 px-4 py-3.5');
    const content = (
        <>
            {media}
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="type-label">{title}</span>
                <span className="type-small text-muted-foreground">{line}</span>
            </span>
        </>
    );

    return href !== undefined ? (
        <Link href={href} className={className}>
            {content}
        </Link>
    ) : (
        <button type="button" onClick={onClick} className={className}>
            {content}
        </button>
    );
}

/**
 * A template as a small picture of what it runs: its own mark, then the
 * services it brings (database, worker…) joined by a hairline, the way they
 * sit on the canvas.
 */
export function TemplateTile({
    template,
    category,
    onOpen,
}: {
    template: Template;
    category?: string;
    onOpen: (template: Template) => void;
}) {
    const others = [
        ...new Set(
            template.preview.services
                .map((service) => service.logo)
                .filter((logo) => logo !== template.logo),
        ),
    ].slice(0, 2);

    return (
        <button
            type="button"
            onClick={() => onOpen(template)}
            className={cn(CARD, 'h-full w-full flex-col')}
        >
            <span
                aria-hidden="true"
                className="flex h-[76px] items-center justify-center border-b bg-recessed sm:h-[100px]"
            >
                <Logo
                    kind={template.logo}
                    name={template.name}
                    size={44}
                    decorative
                    className="shadow-card"
                />
                {others.map((logo) => (
                    <Connected key={logo}>
                        <Logo kind={logo} size={32} decorative />
                    </Connected>
                ))}
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5 px-4 py-3.5">
                <span className="flex min-w-0 items-baseline justify-between gap-2">
                    <span className="truncate type-label text-foreground">
                        {template.name}
                    </span>
                    {category && (
                        <span className="hidden shrink-0 type-small text-faint sm:inline">
                            {category}
                        </span>
                    )}
                </span>
                <span className="line-clamp-1 type-small text-muted-foreground">
                    {template.tagline}
                </span>
            </span>
        </button>
    );
}

function Connected({
    wide = false,
    children,
}: {
    wide?: boolean;
    children: ReactNode;
}) {
    return (
        <>
            <span
                className={cn('h-px bg-border-strong', wide ? 'w-7' : 'w-5')}
            />
            {children}
        </>
    );
}
