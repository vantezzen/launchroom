import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, ChevronRight, Plus } from 'lucide-react';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { Status } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { SourceLogo } from '@/features/imports/source-picker';
import { labelOf, vocabulary } from '@/lib/vocabulary';
import { create, index as importsIndex } from '@/routes/imports';
import { destroy } from '@/routes/imports/sources';
import { store as runFromSource } from '@/routes/imports/sources/runs';
import { index as projectsIndex } from '@/routes/projects';

type Props = App.Data.Imports.Pages.ImportsIndexPageData;

const RUN_STATE: Record<
    App.Enums.Imports.ImportRunStatus,
    App.Enums.StatusTone
> = {
    discovering: 'progress',
    planning: 'idle',
    running: 'progress',
    needs_you: 'warning',
    finished: 'active',
    finished_with_issues: 'warning',
    cancelled: 'idle',
};

/** The sources a team imported from: one row per run, newest first, and accounts kept connected. */
export default function ImportsIndex({ runs, sources }: Props) {
    const connected = sources.filter((source) => source.connected);

    return (
        <>
            <Head title="Imports" />
            <Page size="narrow" className="gap-10">
                <PageHeader
                    title="Imports"
                    actions={
                        runs.length > 0 && (
                            <Button asChild>
                                <Link href={create().url}>
                                    <Plus aria-hidden="true" />
                                    New import
                                </Link>
                            </Button>
                        )
                    }
                />

                {runs.length === 0 ? (
                    <EmptyImports />
                ) : (
                    <ul className="flex flex-col overflow-hidden rounded-xl border bg-card shadow-card">
                        {runs.map((run) => (
                            <li
                                key={run.id}
                                className="border-b last:border-b-0"
                            >
                                <Link
                                    href={run.href}
                                    className="flex items-center gap-3.5 px-4 py-3.5 transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none sm:px-5"
                                >
                                    <SourceLogo
                                        kind={run.sourceKind}
                                        size={32}
                                    />
                                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <span className="truncate type-label">
                                            Import from {run.sourceLabel}
                                        </span>
                                        <span className="truncate type-small text-muted-foreground">
                                            {run.projectsTotal > 0
                                                ? `${run.projectsReady} of ${run.projectsTotal} projects ready, `
                                                : ''}
                                            started{' '}
                                            <TimeAgo
                                                value={
                                                    run.startedAt ??
                                                    run.createdAt
                                                }
                                            />
                                        </span>
                                    </span>
                                    <Status
                                        state={RUN_STATE[run.status]}
                                        label={
                                            labelOf(
                                                vocabulary.Imports
                                                    .ImportRunStatus,
                                                run.status,
                                            ) ?? run.status
                                        }
                                        className="shrink-0 max-sm:hidden"
                                    />
                                    <ChevronRight
                                        aria-hidden="true"
                                        className="size-4 shrink-0 text-faint"
                                    />
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                {connected.length > 0 && (
                    <Section
                        title="Connected accounts"
                        description="Kept after their import, so the next one needs no token."
                    >
                        <ul className="flex flex-col overflow-hidden rounded-xl border bg-card">
                            {connected.map((source) => (
                                <li
                                    key={source.id}
                                    className="flex flex-wrap items-center gap-3 border-b px-4 py-3 last:border-b-0 sm:px-5"
                                >
                                    <SourceLogo kind={source.kind} size={32} />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="truncate type-label">
                                            {source.label}
                                        </span>
                                        <span className="truncate type-small text-muted-foreground">
                                            {source.account ??
                                                source.baseUrl ??
                                                'Connected'}
                                        </span>
                                    </span>
                                    <ConfirmPopover
                                        title={`Disconnect ${source.label}?`}
                                        consequence="launchroom deletes its copy of the token. Revoke it at the source too."
                                        confirmLabel="Disconnect"
                                        tone="destructive"
                                        onConfirm={() =>
                                            router.delete(
                                                destroy(source.id).url,
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Button variant="ghost" size="sm">
                                            Disconnect
                                        </Button>
                                    </ConfirmPopover>
                                    <Button asChild variant="outline" size="sm">
                                        <Link
                                            href={runFromSource(source.id).url}
                                            method="post"
                                            as="button"
                                        >
                                            Import again
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}
            </Page>
        </>
    );
}

/** Nothing imported yet: the three platforms as a small stack, one line, one action. */
function EmptyImports() {
    return (
        <div className="flex flex-col items-center gap-5 rounded-xl border border-dashed px-6 py-12 text-center">
            <span aria-hidden="true" className="flex items-center -space-x-2">
                <SourceLogo kind="dokploy" size={44} className="shadow-card" />
                <SourceLogo
                    kind="coolify"
                    size={44}
                    className="relative shadow-card"
                />
                <SourceLogo kind="railway" size={44} className="shadow-card" />
            </span>
            <div className="flex flex-col gap-1">
                <p className="type-heading">Bring your projects over</p>
                <p className="max-w-[52ch] type-body text-muted-foreground">
                    Apps, databases with their data, variables, domains and cron
                    jobs, from Dokploy, Coolify, Railway, Heroku, Vercel,
                    Netlify or Render.
                </p>
            </div>
            <Button asChild>
                <Link href={create().url}>
                    Import from another platform
                    <ArrowRight aria-hidden="true" />
                </Link>
            </Button>
        </div>
    );
}

ImportsIndex.layout = {
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
    ],
};
