import { ChevronDown, Link2, Server, TriangleAlert } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactElement } from 'react';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { Button } from '@/components/ui/button';
import { Logo } from '@/components/logo';
import { ProjectIcon } from '@/components/project-icon';
import { BlueprintCanvas } from '@/features/blueprints/blueprint-canvas';
import { NoteList } from '@/features/blueprints/note-list';
import { formatBytes, listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { itemLogo } from './inventory';
import { NeedsYouList } from './needs-you';
import type { Answer, RepositoryOption } from './needs-you';
import { sourceProjectNames } from './plan';
import { sourceLabel } from './sources';
import type { SourceKind } from './sources';

type Plan = App.Data.Imports.ImportPlan;
type Preview = App.Data.Blueprints.BlueprintPreviewData;
type Stats = App.Data.Imports.Pages.ImportPlanStatsData;

const STATS: {
    key: 'projects' | 'apps' | 'databases' | 'domains' | 'crons';
    one: string;
    many: string;
}[] = [
    { key: 'projects', one: 'Project', many: 'Projects' },
    { key: 'apps', one: 'App', many: 'Apps' },
    { key: 'databases', one: 'Database', many: 'Databases' },
    { key: 'domains', one: 'Domain', many: 'Domains' },
    { key: 'crons', one: 'Cron job', many: 'Cron jobs' },
];

/** What launchroom creates, as one strip of numbers (Linear's recap). */
export function StatStrip({ stats }: { stats: Stats }) {
    return (
        <dl className="grid grid-cols-3 overflow-hidden rounded-xl border bg-card shadow-card sm:grid-cols-5">
            {STATS.map((stat, index) => (
                <div
                    key={stat.key}
                    className={cn(
                        'flex flex-col-reverse gap-0.5 px-4 py-3.5',
                        index > 0 && 'border-l',
                        index === 3 && 'max-sm:border-l-0',
                        index >= 3 && 'max-sm:border-t',
                        stats[stat.key] === 0 && 'text-muted-foreground',
                    )}
                >
                    <dt className="type-small text-muted-foreground">
                        {stats[stat.key] === 1 ? stat.one : stat.many}
                    </dt>
                    <dd className="type-stat">{stats[stat.key]}</dd>
                </div>
            ))}
        </dl>
    );
}

/** "Copies about 14 GB of data. Your apps on Dokploy keep running until you switch domains." */
export function consequenceLine(
    plan: Plan,
    stats: Stats,
    source: SourceKind,
): string {
    // Only what launchroom copies itself: uploads and empty starts aren't copies.
    const copied = plan.data.filter(
        (item) =>
            item.path === 'same_host' ||
            item.path === 'url' ||
            item.path === 'backup_file' ||
            item.path === 'backup_link',
    ).length;
    const copies =
        copied === 0
            ? null
            : stats.expectedBytes > 0
              ? `Copies about ${formatBytes(stats.expectedBytes)} of data.`
              : `Copies ${copied === 1 ? 'one database' : `${copied} databases`}.`;
    const keeps = `Your apps on ${sourceLabel(source)} keep running until you switch domains.`;

    return copies ? `${copies} ${keeps}` : keeps;
}

/**
 * One launchroom project as it will look (docs/notes 04 §4): its name, the
 * source projects it comes from, the mini canvas, the grouping line when
 * apps were joined around a shared database, where it runs, and its notes
 * folded.
 */
export function PlannedProjectCard({
    project,
    preview,
    sourceNames,
}: {
    project: App.Data.Imports.PlannedProject;
    preview: Preview;
    sourceNames: string[];
}) {
    const notesId = useId();
    const [notesOpen, setNotesOpen] = useState(false);
    const notes = [
        ...project.notes,
        ...project.blueprint.services.flatMap((service) => service.notes),
    ];
    const fit = project.fit;

    return (
        <article className="overflow-hidden rounded-xl border bg-card shadow-card">
            <header className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 pt-4 pb-3 sm:px-5">
                <ProjectIcon name={project.name} size={32} />
                <div className="flex min-w-0 flex-1 flex-col">
                    <h3 className="truncate type-heading">{project.name}</h3>
                    <p className="truncate type-small text-muted-foreground">
                        From {listNames(sourceNames)}
                    </p>
                </div>
                <span
                    className={cn(
                        'inline-flex items-center gap-1.5 type-small',
                        fit.fits ? 'text-muted-foreground' : 'text-foreground',
                    )}
                >
                    {fit.fits ? (
                        <Server aria-hidden="true" className="size-3.5" />
                    ) : (
                        <TriangleAlert
                            aria-hidden="true"
                            className="size-3.5 text-status-progress"
                        />
                    )}
                    {fit.fits
                        ? fit.serverName
                            ? `Runs on ${fit.serverName}`
                            : 'Fits on your servers'
                        : (fit.problems[0] ?? 'Needs a server with more room')}
                </span>
            </header>

            {project.joinedBecause && (
                <p className="mx-4 mb-3 flex items-start gap-2 rounded-lg bg-recessed px-3 py-2 type-small text-muted-foreground sm:mx-5">
                    <Link2
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0"
                    />
                    <span>{project.joinedBecause}</span>
                </p>
            )}

            <div className="border-t bg-recessed/50 p-3 sm:p-4">
                <BlueprintCanvas preview={preview} />
            </div>

            {notes.length > 0 && (
                <div className="border-t">
                    <button
                        type="button"
                        onClick={() => setNotesOpen(!notesOpen)}
                        aria-expanded={notesOpen}
                        aria-controls={notesId}
                        className="flex h-11 w-full items-center gap-2 px-4 type-label text-muted-foreground transition-colors duration-fast hover:bg-hover hover:text-foreground focus-visible:bg-hover focus-visible:outline-none sm:px-5"
                    >
                        <span className="flex-1 text-left">
                            {notes.length === 1
                                ? '1 note on how it translates'
                                : `${notes.length} notes on how it translates`}
                        </span>
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-4 text-faint transition-transform duration-base',
                                notesOpen && 'rotate-180',
                            )}
                        />
                    </button>
                    {notesOpen && (
                        <div id={notesId} className="px-4 pb-4 sm:px-5">
                            <NoteList notes={notes} />
                        </div>
                    )}
                </div>
            )}
        </article>
    );
}

/**
 * Step 4, Review (docs/notes 04 §4): the stat strip of what gets created,
 * a mini canvas per launchroom project, Needs input with one answer per
 * question, and everything that maps cleanly folded into one line. The
 * consequence line and Start import are the page's footer.
 */
export function ReviewStep({
    plan,
    stats,
    previews,
    projects,
    source,
    onAnswer,
    answering = false,
    repositories,
    serverIps,
}: {
    plan: Plan;
    stats: Stats;
    /** `BlueprintPreview::of` per planned project, by key. */
    previews: Record<string, Preview>;
    /** The source's projects (names and item kinds). */
    projects: App.Data.Imports.Pages.ImportSourceProjectData[];
    source: SourceKind;
    onAnswer: (answer: Answer) => void;
    answering?: boolean;
    repositories?: RepositoryOption[];
    serverIps?: string[];
}) {
    const foldId = useId();
    const [folded, setFolded] = useState(true);
    const skipped = plan.services.filter(
        (service) => service.status === 'cant_import',
    );
    const logos = new Map(
        projects
            .flatMap((project) => project.items)
            .map((item) => [item.ref, itemLogo(item)]),
    );

    return (
        <div className="flex flex-col gap-5">
            {plan.projects.length === 0 ? (
                <p className="rounded-xl border border-dashed px-5 py-8 text-center type-body text-muted-foreground">
                    {plan.services.some(
                        (service) => service.status === 'already_imported',
                    )
                        ? 'Everything you chose was imported before. Go back and use Import again on a project to bring it over once more.'
                        : 'Nothing is chosen yet. Go back and choose the projects to import.'}
                </p>
            ) : (
                <StatStrip stats={stats} />
            )}

            <NeedsYouList
                questions={plan.questions}
                source={source}
                onAnswer={onAnswer}
                busy={answering}
                repositories={repositories}
                serverIps={serverIps}
            />

            <ul className="flex flex-col gap-4">
                {plan.projects.map((project) => (
                    <li key={project.key}>
                        <PlannedProjectCard
                            project={project}
                            preview={
                                previews[project.key] ?? {
                                    services: [],
                                    edges: [],
                                    cpus: 0,
                                    memoryMb: 0,
                                    volumes: 0,
                                    sharedVariables: 0,
                                }
                            }
                            sourceNames={sourceProjectNames(
                                projects,
                                project.sourceProjects,
                            )}
                        />
                    </li>
                ))}
            </ul>

            {(stats.imported > 0 ||
                plan.warnings.length > 0 ||
                skipped.length > 0) && (
                <div className="overflow-hidden rounded-xl border bg-card">
                    <button
                        type="button"
                        onClick={() => setFolded(!folded)}
                        aria-expanded={!folded}
                        aria-controls={foldId}
                        className="flex min-h-12 w-full items-center gap-3 px-4 py-3 text-left transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none sm:px-5"
                    >
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span className="type-label">
                                {stats.unchanged} of {stats.imported} map
                                without changes
                            </span>
                            {(plan.warnings.length > 0 ||
                                skipped.length > 0) && (
                                <span className="type-small text-muted-foreground">
                                    {[
                                        skipped.length > 0 &&
                                            `${skipped.length} can't be imported`,
                                        plan.warnings.length > 0 &&
                                            (plan.warnings.length === 1
                                                ? '1 thing to check'
                                                : `${plan.warnings.length} things to check`),
                                    ]
                                        .filter(Boolean)
                                        .join(', ')}
                                </span>
                            )}
                        </span>
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-4 text-faint transition-transform duration-base',
                                !folded && 'rotate-180',
                            )}
                        />
                    </button>
                    {!folded && (
                        <div
                            id={foldId}
                            className="flex flex-col gap-4 border-t px-4 py-4 sm:px-5"
                        >
                            {plan.warnings.length > 0 && (
                                <ul className="flex flex-col gap-2">
                                    {plan.warnings.map((warning) => (
                                        <li
                                            key={warning}
                                            className="flex items-start gap-2 type-small"
                                        >
                                            <TriangleAlert
                                                aria-hidden="true"
                                                className="mt-0.5 size-3.5 shrink-0 text-status-progress"
                                            />
                                            <span>
                                                <span className="sr-only">
                                                    Check this:{' '}
                                                </span>
                                                {warning}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <ul className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                                {plan.services
                                    .filter(
                                        (service) =>
                                            service.status !== 'left_out',
                                    )
                                    .map((service) => (
                                        <li
                                            key={service.ref}
                                            className="flex min-w-0 items-center gap-2.5"
                                        >
                                            <Logo
                                                kind={
                                                    logos.get(service.ref) ??
                                                    'app'
                                                }
                                                name={service.name}
                                                size={20}
                                                decorative
                                                className={cn(
                                                    service.status ===
                                                        'cant_import' &&
                                                        'opacity-50',
                                                )}
                                            />
                                            <span className="min-w-0 flex-1 truncate type-body">
                                                {service.name}
                                            </span>
                                            <span className="shrink-0 type-small text-muted-foreground">
                                                {serviceWhere(service, plan)}
                                            </span>
                                        </li>
                                    ))}
                            </ul>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** Where a source item went: "into shop", "Can't import", "Already imported". */
function serviceWhere(
    service: App.Data.Imports.PlannedService,
    plan: Plan,
): string {
    switch (service.status) {
        case 'cant_import':
            return "Can't import";
        case 'already_imported':
            return 'Already imported';
        case 'left_out':
            return 'Left out';
        default: {
            const project = plan.projects.find(
                (entry) => entry.key === service.project,
            );

            return project ? `into ${project.name}` : 'Imported';
        }
    }
}

/**
 * Review's footer: the consequence line across the card, then Back on the
 * left and Start import on the right, with the reason beside it while it
 * can't start.
 */
export function ReviewFooter({
    consequence,
    onBack,
    blocked,
    action,
}: {
    consequence: string;
    onBack: () => void;
    blocked?: string | null;
    action: ReactElement<{ 'aria-describedby'?: string }>;
}) {
    return (
        <div className="flex w-full flex-col gap-4">
            <p className="type-body text-muted-foreground">{consequence}</p>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Button variant="ghost" onClick={onBack} className="-ml-3">
                    Back
                </Button>
                <ReasonHint align="end" reason={blocked}>
                    {action}
                </ReasonHint>
            </div>
        </div>
    );
}
