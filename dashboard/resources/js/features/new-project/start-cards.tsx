import { Link } from '@inertiajs/react';
import {
    ArrowRightLeft,
    Container,
    FileCode2,
    Plus,
    SquareDashed,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { cn } from '@/lib/utils';

type Template = App.Data.Templates.TemplateSummaryData;

const CARD =
    'group relative flex overflow-hidden rounded-[14px] border bg-card text-left shadow-card transition-[border-color,box-shadow] duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none';

/** The canvas' dot grid: the one functional pattern (design-system §1.9). */
const DOTS =
    'bg-[radial-gradient(var(--border-strong)_1px,transparent_1.2px)] [background-size:12px_12px]';

/** Phones: a row with the picture left; wider: a tile with the picture on top. */
const START_CARD = 'flex-row sm:flex-col';

const STAGE =
    'flex w-[116px] shrink-0 items-center justify-center border-r bg-recessed sm:h-[88px] sm:w-full sm:border-r-0 sm:border-b';

/**
 * "Start with a blank canvas": the empty canvas in miniature (three group
 * frames waiting for services) beside the name and one line.
 */
export function BlankCanvasCard({ onStart }: { onStart: () => void }) {
    return (
        <button
            type="button"
            onClick={onStart}
            className={cn(CARD, START_CARD)}
        >
            <span aria-hidden="true" className={cn(STAGE, 'gap-1.5', DOTS)}>
                {[0, 1, 2].map((frame) => (
                    <span
                        key={frame}
                        className="flex h-[54px] w-[26px] items-center justify-center rounded-[8px] border border-dashed border-border-strong bg-card/80"
                    >
                        <Plus className="size-3 text-faint transition-colors duration-fast group-hover:text-foreground" />
                    </span>
                ))}
            </span>
            <StartText
                title="Start with a blank canvas"
                line="Add services, databases and images yourself."
            />
        </button>
    );
}

/**
 * "Import a Compose file": the start of a compose.yml beside the name.
 */
export function ComposeCard({ href }: { href: string }) {
    return (
        <Link href={href} className={cn(CARD, START_CARD)}>
            <span aria-hidden="true" className={STAGE}>
                <span className="flex flex-col rounded-[8px] border bg-card px-2.5 py-2 font-mono text-[10px] leading-[15px] text-muted-foreground shadow-card">
                    <span>
                        <span className="text-foreground">services</span>:
                    </span>
                    <span className="pl-2.5">
                        <span className="text-foreground">web</span>: …
                    </span>
                    <span className="pl-2.5">
                        <span className="text-foreground">db</span>: …
                    </span>
                </span>
            </span>
            <StartText
                title="Import a Compose file"
                line="Each service in your compose.yml joins the canvas."
            />
        </Link>
    );
}

/**
 * "Deploy a Docker image" (U04): an image name with its mark, the way it
 * appears in the field, beside the name and one line.
 */
export function DockerImageCard({ onStart }: { onStart: () => void }) {
    return (
        <button
            type="button"
            onClick={onStart}
            className={cn(CARD, START_CARD)}
        >
            <span aria-hidden="true" className={STAGE}>
                <span className="flex items-center gap-1.5 rounded-[8px] border bg-card py-1.5 pr-2.5 pl-1.5 shadow-card">
                    <Logo kind="docker" size={20} decorative />
                    <span className="font-mono text-[11px] text-foreground">
                        nginx:alpine
                    </span>
                </span>
            </span>
            <StartText
                title="Deploy a Docker image"
                line="Any public image, or a private one you signed in for."
            />
        </button>
    );
}

/**
 * The rarer ways to start as one quiet row under repositories and templates
 * (PRJ-4): text buttons with a small icon each.
 */
export function OtherWaysToStart({
    composeHref,
    importHref,
    onStartEmpty,
    onImage,
}: {
    composeHref: string;
    /** Import from another platform (D134), for people who may. */
    importHref?: string;
    onStartEmpty: () => void;
    onImage: () => void;
}) {
    const item =
        'inline-flex items-center gap-1.5 rounded-sm type-label text-muted-foreground underline-offset-4 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

    return (
        <nav
            aria-label="Other ways to start"
            className="flex flex-wrap items-center justify-center gap-x-5 gap-y-2 border-t pt-6"
        >
            <span className="type-small text-faint">Other ways to start</span>
            <button type="button" onClick={onStartEmpty} className={item}>
                <SquareDashed aria-hidden="true" className="size-4" />
                Blank canvas
            </button>
            <button type="button" onClick={onImage} className={item}>
                <Container aria-hidden="true" className="size-4" />
                Docker image
            </button>
            <Link href={composeHref} className={item}>
                <FileCode2 aria-hidden="true" className="size-4" />
                Compose file
            </Link>
            {importHref && (
                <Link href={importHref} className={item}>
                    <ArrowRightLeft aria-hidden="true" className="size-4" />
                    Another platform
                </Link>
            )}
        </nav>
    );
}

function StartText({ title, line }: { title: string; line: string }) {
    return (
        <span className="flex min-w-0 flex-col justify-center gap-0.5 px-4 py-4 sm:py-3.5">
            <span className="type-label text-[14px] text-foreground">
                {title}
            </span>
            <span className="type-small text-muted-foreground">{line}</span>
        </span>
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
                className="flex h-[76px] items-center justify-center border-b bg-recessed sm:h-[96px]"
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

function Connected({ children }: { children: ReactNode }) {
    return (
        <>
            <span className="h-px w-5 bg-border-strong" />
            {children}
        </>
    );
}
