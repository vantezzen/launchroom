import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    ChevronRight,
    CircleCheck,
    CircleX,
    FolderOpen,
    Globe,
    KeyRound,
    TriangleAlert,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { ProjectIcon } from '@/components/project-icon';
import { StatusIcon } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { MoveMark } from './run-view';

type Done = App.Data.Imports.Pages.ImportDoneData;

const TONE_ICON: Partial<Record<StatusState, typeof CircleCheck>> = {
    active: CircleCheck,
    failed: CircleX,
    warning: TriangleAlert,
    progress: TriangleAlert,
};

const TONE_DISC: Record<StatusState, string> = {
    active: 'bg-status-ok-soft text-status-ok',
    failed: 'bg-status-progress-soft text-status-progress',
    warning: 'bg-status-progress-soft text-status-progress',
    progress: 'bg-status-progress-soft text-status-progress',
    idle: 'bg-hover text-muted-foreground',
    staged: 'bg-signal-soft text-signal',
};

const TONE_SR: Partial<Record<StatusState, string>> = {
    failed: 'Failed: ',
    warning: 'Needs a look: ',
    progress: 'Needs a look: ',
};

/**
 * The finished import (docs/notes 04 §6): a summary never greener than its
 * worst row ("7 of 8 apps run on launchroom. 1 needs a look."), the rows
 * worst first with their fix, then next steps as rows: open each project,
 * switch domains, revoke the token at the source. A partial failure is an
 * amber disc and a row with its fix, never a red page.
 */
export function DoneSummary({
    done,
    source,
    projects,
    cutoverHref,
}: {
    done: Done;
    source: App.Enums.Imports.ImportSourceKind;
    /** The created projects, for "Open shop". */
    projects: { name: string; href: string | null }[];
    cutoverHref?: string;
}) {
    const Icon = TONE_ICON[done.tone] ?? CircleCheck;
    const opened = projects.filter(
        (project): project is { name: string; href: string } =>
            project.href !== null,
    );

    return (
        <div className="flex flex-col gap-8">
            <section className="overflow-hidden rounded-xl border bg-card shadow-card">
                <div className="flex flex-col gap-5 p-5 sm:flex-row sm:items-start sm:p-6">
                    <span
                        aria-hidden="true"
                        className={cn(
                            'flex size-11 shrink-0 items-center justify-center rounded-full',
                            TONE_DISC[done.tone],
                        )}
                    >
                        <Icon className="size-5" />
                    </span>
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h2 className="type-stat">{done.title}</h2>
                        {done.staysAtSource.length > 0 && (
                            <p className="type-body text-muted-foreground">
                                {done.staysAtSource.join(' ')}
                            </p>
                        )}
                    </div>
                    <span className="hidden sm:block">
                        <MoveMark source={source} />
                    </span>
                </div>
                {done.rows.length > 0 && (
                    <ul className="flex flex-col border-t">
                        {done.rows.map((row) => (
                            <li
                                key={row.title}
                                className="border-b last:border-b-0"
                            >
                                <DoneRow row={row} />
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section
                aria-labelledby="next-steps"
                className="flex flex-col gap-3.5"
            >
                <h2 id="next-steps" className="type-heading">
                    Next steps
                </h2>
                <ul className="flex flex-col overflow-hidden rounded-xl border bg-card">
                    {opened.map((project) => (
                        <NextRow
                            key={project.href}
                            href={project.href}
                            icon={<ProjectIcon name={project.name} size={32} />}
                            title={`Open ${project.name}`}
                            detail="Compare it with the old setup on its launchroom address."
                        />
                    ))}
                    {done.domainsToSwitch > 0 && cutoverHref && (
                        <NextRow
                            href={cutoverHref}
                            icon={
                                <Tile>
                                    <Globe className="size-4" />
                                </Tile>
                            }
                            title={
                                done.domainsToSwitch === 1
                                    ? 'Switch 1 domain'
                                    : `Switch ${done.domainsToSwitch} domains`
                            }
                            detail="Check each app first, then point its DNS here."
                            primary
                        />
                    )}
                    <li className="flex items-start gap-3 border-b px-4 py-3.5 last:border-b-0 sm:px-5">
                        <Tile>
                            <KeyRound className="size-4" />
                        </Tile>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="type-label">
                                {done.tokenDeleted
                                    ? 'Revoke the token at the source'
                                    : 'The connection stays for the next import'}
                            </span>
                            <span className="type-small text-muted-foreground">
                                {done.tokenDeleted
                                    ? `launchroom deleted its copy. ${done.revokeHint}`
                                    : done.revokeHint}
                            </span>
                        </span>
                    </li>
                </ul>
            </section>
        </div>
    );
}

function DoneRow({ row }: { row: App.Data.Imports.Pages.ImportDoneRowData }) {
    const body = (
        <>
            <StatusIcon state={row.tone} className="mt-1 size-3.5 shrink-0" />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body font-medium [overflow-wrap:anywhere]">
                    {TONE_SR[row.tone] && (
                        <span className="sr-only">{TONE_SR[row.tone]}</span>
                    )}
                    {row.title}
                </span>
                {row.detail && (
                    <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {row.detail}
                    </span>
                )}
            </span>
        </>
    );
    const classes = 'flex min-h-12 items-start gap-3 px-4 py-3 sm:px-5';

    return row.href ? (
        <Link
            href={row.href}
            className={cn(
                classes,
                'transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none',
            )}
        >
            {body}
            <ChevronRight
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-faint"
            />
        </Link>
    ) : (
        <div className={classes}>{body}</div>
    );
}

function NextRow({
    href,
    icon,
    title,
    detail,
    primary = false,
}: {
    href: string;
    icon: ReactNode;
    title: string;
    detail: string;
    primary?: boolean;
}) {
    return (
        <li className="border-b last:border-b-0">
            <div className="flex items-center gap-3 px-4 py-3.5 sm:px-5">
                {icon}
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="type-label">{title}</span>
                    <span className="type-small text-muted-foreground">
                        {detail}
                    </span>
                </span>
                <Button
                    asChild
                    size="sm"
                    variant={primary ? 'default' : 'outline'}
                >
                    <Link href={href}>
                        {primary ? (
                            <>
                                Switch domains
                                <ArrowRight aria-hidden="true" />
                            </>
                        ) : (
                            <>
                                <FolderOpen aria-hidden="true" />
                                Open
                            </>
                        )}
                    </Link>
                </Button>
            </div>
        </li>
    );
}

function Tile({ children }: { children: ReactNode }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-8 shrink-0 items-center justify-center rounded-[9px] border bg-card text-muted-foreground"
        >
            {children}
        </span>
    );
}
