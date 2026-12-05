import { Ban, ChevronDown, History, TriangleAlert } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { CardChip } from '@/components/cards/object-card';
import { Logo } from '@/components/logo';
import { ProjectIcon } from '@/components/project-icon';
import { Checkbox } from '@/components/ui/checkbox';
import { plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { countsOf, itemLogo, itemSubtitle } from './inventory';
import type { SourceItem } from './inventory';

type Question = App.Data.Imports.NeedsYouQuestion;

export type ItemState =
    | 'ready'
    | 'needs_you'
    | 'cant_import'
    | 'already_imported'
    | 'left_out';

/** What a row shows: the plan's status, or left out by the reader's choice. */
export function itemState(item: SourceItem, leftOut: boolean): ItemState {
    return leftOut ? 'left_out' : item.status;
}

/**
 * A project at the source (docs/notes 04 §3): its initials tile, name and
 * sub-counts, a checkbox when choosing, and its apps and databases as
 * compact rows with their state. Ready rows carry no mark; "Needs a choice"
 * is an amber ⚠ with the question, "Can't import" a grey ⊘ with the
 * reason, "Already imported" a grey history mark with Import again. The
 * rows fold away; a project that needs something opens by default.
 */
export function SourceProjectCard({
    name,
    items,
    environments = [],
    questions = [],
    selectable = false,
    selected = true,
    onSelectedChange,
    leftOut = [],
    onLeaveOut,
    importAgain = false,
    onImportAgain,
    defaultOpen,
}: {
    name: string;
    items: SourceItem[];
    /** Its environments; long-lived ones besides production come along. */
    environments?: App.Data.Imports.Pages.ImportSourceEnvironmentData[];
    /** Open questions, matched to rows by `subject`. */
    questions?: Question[];
    /** "Choose projects": a checkbox on the card and on each row. */
    selectable?: boolean;
    selected?: boolean;
    onSelectedChange?: (selected: boolean) => void;
    /** Refs left out of this import. */
    leftOut?: string[];
    onLeaveOut?: (ref: string, out: boolean) => void;
    /** Bring the items an earlier import created again, as a second copy. */
    importAgain?: boolean;
    onImportAgain?: (again: boolean) => void;
    defaultOpen?: boolean;
}) {
    const bodyId = useId();
    const states = items.map((item) =>
        itemState(item, leftOut.includes(item.ref)),
    );
    const needs = states.filter((state) => state === 'needs_you').length;
    const blocked = states.filter((state) => state === 'cant_import').length;
    const already = states.filter(
        (state) => state === 'already_imported',
    ).length;
    const [open, setOpen] = useState(defaultOpen ?? needs > 0);
    const counts = countsOf(items);
    const dimmed = selectable && !selected;

    return (
        <article
            className={cn(
                'overflow-hidden rounded-xl border bg-card shadow-card transition-[border-color,opacity] duration-base',
                selectable && selected && 'border-border-strong',
                dimmed && 'shadow-none',
            )}
        >
            <div className="flex items-center gap-3 px-4 py-3.5 sm:px-5">
                {selectable && (
                    <Checkbox
                        checked={selected}
                        onCheckedChange={(checked) =>
                            onSelectedChange?.(checked === true)
                        }
                        aria-label={`Import ${name}`}
                    />
                )}
                <ProjectIcon
                    name={name}
                    size={32}
                    className={cn(dimmed && 'opacity-60')}
                />
                <button
                    type="button"
                    onClick={() => setOpen(!open)}
                    aria-expanded={open}
                    aria-controls={bodyId}
                    className="flex min-w-0 flex-1 items-center gap-3 rounded-md text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                >
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span
                            className={cn(
                                'truncate type-heading',
                                dimmed && 'text-muted-foreground',
                            )}
                        >
                            {name}
                        </span>
                        <span className="flex flex-wrap items-center gap-x-3 gap-y-0.5 type-small text-muted-foreground">
                            {needs > 0 && (
                                <span className="inline-flex items-center gap-1 text-foreground">
                                    <TriangleAlert
                                        aria-hidden="true"
                                        className="size-3.5 text-status-progress"
                                    />
                                    {needs === 1
                                        ? '1 needs a choice'
                                        : `${needs} need a choice`}
                                </span>
                            )}
                            {blocked > 0 && (
                                <span className="inline-flex items-center gap-1">
                                    <Ban
                                        aria-hidden="true"
                                        className="size-3.5"
                                    />
                                    {blocked} can't be imported
                                </span>
                            )}
                            {already > 0 && (
                                <span className="inline-flex items-center gap-1">
                                    <History
                                        aria-hidden="true"
                                        className="size-3.5"
                                    />
                                    {importAgain
                                        ? 'Imported again as a second copy'
                                        : already === items.length
                                          ? 'Already imported'
                                          : `${already} already imported`}
                                </span>
                            )}
                            {needs + blocked + already === 0 && (
                                <span>
                                    {dimmed
                                        ? 'Not imported'
                                        : 'Ready to import'}
                                </span>
                            )}
                        </span>
                    </span>
                    <span className="hidden flex-wrap justify-end gap-1.5 sm:flex">
                        {counts.apps > 0 && (
                            <CardChip outline>
                                {plural(counts.apps, 'app')}
                            </CardChip>
                        )}
                        {counts.databases > 0 && (
                            <CardChip outline>
                                {plural(counts.databases, 'database')}
                            </CardChip>
                        )}
                        {counts.domains > 0 && (
                            <CardChip outline>
                                {plural(counts.domains, 'domain')}
                            </CardChip>
                        )}
                        {counts.crons > 0 && (
                            <CardChip outline>
                                {plural(counts.crons, 'cron job')}
                            </CardChip>
                        )}
                    </span>
                    <ChevronDown
                        aria-hidden="true"
                        className={cn(
                            'size-4 shrink-0 text-faint transition-transform duration-base',
                            open && 'rotate-180',
                        )}
                    />
                </button>
                {already > 0 && onImportAgain && (
                    <button
                        type="button"
                        onClick={() => onImportAgain(!importAgain)}
                        className="shrink-0 rounded-sm type-label text-muted-foreground underline-offset-4 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        {importAgain ? 'Leave it out' : 'Import again'}
                    </button>
                )}
            </div>

            {open && (
                <ul
                    id={bodyId}
                    className="flex flex-col border-t bg-recessed/60"
                >
                    {items.map((item, index) => (
                        <ItemRow
                            key={item.ref}
                            item={item}
                            state={states[index]}
                            question={questions.find(
                                (question) => question.subject === item.ref,
                            )}
                            selectable={selectable && selected}
                            again={importAgain}
                            onLeaveOut={onLeaveOut}
                        />
                    ))}
                    {items.length === 0 && (
                        <li className="px-4 py-3 type-small text-muted-foreground sm:px-5">
                            Nothing in this project's production environment.
                        </li>
                    )}
                    <EnvironmentRow
                        environments={environments}
                        selectable={selectable && selected}
                        leftOut={leftOut}
                        onLeaveOut={onLeaveOut}
                    />
                </ul>
            )}
        </article>
    );
}

function ItemRow({
    item,
    state,
    question,
    selectable,
    again,
    onLeaveOut,
}: {
    item: SourceItem;
    state: ItemState;
    question?: Question;
    selectable: boolean;
    again: boolean;
    onLeaveOut?: (ref: string, out: boolean) => void;
}) {
    const quiet =
        state === 'cant_import' ||
        state === 'left_out' ||
        (state === 'already_imported' && !again);
    const checkable =
        selectable && state !== 'cant_import' && state !== 'already_imported';

    return (
        <li className="flex min-h-12 items-start gap-3 border-b px-4 py-2.5 last:border-b-0 sm:px-5">
            {selectable && (
                <span className="flex h-8 w-4 items-center">
                    {checkable && (
                        <Checkbox
                            checked={state !== 'left_out'}
                            onCheckedChange={(checked) =>
                                onLeaveOut?.(item.ref, checked !== true)
                            }
                            aria-label={`Import ${item.name}`}
                        />
                    )}
                </span>
            )}
            <Logo
                kind={itemLogo(item)}
                name={item.name}
                size={32}
                decorative
                className={cn(quiet && 'opacity-50')}
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5 pt-px">
                <span className="flex min-w-0 flex-wrap items-baseline gap-x-2">
                    <span
                        className={cn(
                            'truncate type-label',
                            quiet && 'text-muted-foreground',
                        )}
                    >
                        {item.name}
                    </span>
                    <span className="min-w-0 truncate type-small text-muted-foreground">
                        {itemSubtitle(item)}
                    </span>
                </span>
                <StateLine
                    state={state}
                    item={item}
                    question={question}
                    again={again}
                />
            </span>
        </li>
    );
}

function StateLine({
    state,
    item,
    question,
    again,
}: {
    state: ItemState;
    item: SourceItem;
    question?: Question;
    again: boolean;
}) {
    const reason = item.reason;
    let line: ReactNode = null;

    switch (state) {
        case 'needs_you':
            line = (
                <span className="inline-flex items-start gap-1.5 text-foreground">
                    <TriangleAlert
                        aria-hidden="true"
                        className="mt-px size-3.5 shrink-0 text-status-progress"
                    />
                    <span>
                        <span className="sr-only">Needs a choice: </span>
                        {question?.title ??
                            reason ??
                            'Needs a choice in Review'}
                    </span>
                </span>
            );
            break;
        case 'cant_import':
            line = (
                <span className="inline-flex items-start gap-1.5">
                    <Ban
                        aria-hidden="true"
                        className="mt-px size-3.5 shrink-0"
                    />
                    <span>
                        <span className="font-medium">Can't import.</span>{' '}
                        {reason}
                    </span>
                </span>
            );
            break;
        case 'already_imported':
            line = (
                <span className="inline-flex items-center gap-1.5">
                    <History aria-hidden="true" className="size-3.5 shrink-0" />
                    {again
                        ? 'Comes again as a second copy'
                        : 'Already imported'}
                </span>
            );
            break;
        case 'left_out':
            line = 'Left out';
            break;
        default:
            line =
                item.unknownValues > 0 ? (
                    <span className="inline-flex items-center gap-1.5">
                        <TriangleAlert
                            aria-hidden="true"
                            className="size-3.5 shrink-0 text-status-progress"
                        />
                        {item.unknownValues === 1
                            ? '1 variable has no readable value'
                            : `${item.unknownValues} variables have no readable value`}
                    </span>
                ) : null;
    }

    return line ? (
        <span className="type-small text-muted-foreground">{line}</span>
    ) : null;
}

/**
 * The project's environments: production is the one imported with its apps,
 * long-lived ones come along as launchroom environments (and can be left
 * out), short-lived ones become preview settings.
 */
function EnvironmentRow({
    environments,
    selectable,
    leftOut,
    onLeaveOut,
}: {
    environments: App.Data.Imports.Pages.ImportSourceEnvironmentData[];
    selectable: boolean;
    leftOut: string[];
    onLeaveOut?: (ref: string, out: boolean) => void;
}) {
    const others = environments.filter(
        (environment) => !environment.production,
    );

    if (others.length === 0) {
        return null;
    }

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2.5 type-small text-muted-foreground sm:px-5">
            <span>Environments</span>
            {others.map((environment) => {
                const out = leftOut.includes(environment.ref);
                const note = environment.preview
                    ? 'becomes preview settings'
                    : out
                      ? 'left out'
                      : 'comes along';

                return selectable && environment.persistent ? (
                    <label
                        key={environment.ref}
                        className="inline-flex items-center gap-1.5"
                    >
                        <Checkbox
                            checked={!out}
                            onCheckedChange={(checked) =>
                                onLeaveOut?.(environment.ref, checked !== true)
                            }
                        />
                        <span className="text-foreground">
                            {environment.name}
                        </span>
                        {note}
                    </label>
                ) : (
                    <span key={environment.ref}>
                        <span className="text-foreground">
                            {environment.name}
                        </span>{' '}
                        {note}
                    </span>
                );
            })}
        </li>
    );
}
