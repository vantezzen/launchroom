import {
    ArrowUpRight,
    Check,
    CircleCheck,
    Database,
    RefreshCw,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { LiveWait } from '@/components/patterns/live-wait';
import { TrafficSwitch } from '@/components/patterns/traffic-switch';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DnsRecordTable,
    recordFound,
} from '@/features/domains/dns-record-table';
import { cn } from '@/lib/utils';
import { clockTime } from './discovery-progress';
import { LaunchroomTile } from './run-view';
import { SourceLogo } from './source-picker';

type Domain = App.Data.Imports.Pages.ImportCutoverDomainData;
type CopyLatest = App.Data.Imports.Pages.ImportCopyLatestData;

const CHECKED_KEY = 'launchroom.imports.checked';

/** Hostnames the reader confirmed on their launchroom address (per viewer, may be blocked). */
export function useCutoverChecks(): [
    Set<string>,
    (id: string, on: boolean) => void,
] {
    const [checked, setChecked] = useState<Set<string>>(() => {
        try {
            return new Set(
                JSON.parse(
                    window.localStorage.getItem(CHECKED_KEY) ?? '[]',
                ) as string[],
            );
        } catch {
            return new Set();
        }
    });

    useEffect(() => {
        try {
            window.localStorage.setItem(
                CHECKED_KEY,
                JSON.stringify([...checked]),
            );
        } catch {
            // Storage blocked: the check lasts for this visit.
        }
    }, [checked]);

    return [
        checked,
        (id, on) =>
            setChecked((current) => {
                const next = new Set(current);

                if (on) {
                    next.add(id);
                } else {
                    next.delete(id);
                }

                return next;
            }),
    ];
}

/**
 * The final data copy before switching (docs/notes 04 §8): per database the
 * time of the last copy and **Copy latest data**, stated as a consequence
 * and confirmed, because writes made at the source during the copy are lost.
 */
/**
 * What to do at the source before the last copy (Heroku: maintenance mode
 * and workers to 0), with the source's own commands to copy.
 */
export function CutoverHints({
    hints,
}: {
    hints: App.Data.Imports.Pages.ImportCutoverHintData[];
}) {
    if (hints.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-3 rounded-xl border bg-card px-4 py-3.5 sm:px-5">
            {hints.map((hint) => (
                <div key={hint.text} className="flex flex-col gap-2">
                    <p className="type-body">{hint.text}</p>
                    <ul className="flex flex-col gap-1.5">
                        {hint.commands.map((command) => (
                            <li
                                key={command}
                                className="flex min-w-0 items-center gap-1 rounded-md bg-recessed py-1 pr-1 pl-2.5"
                            >
                                <code className="min-w-0 flex-1 type-mono-small [overflow-wrap:anywhere]">
                                    {command}
                                </code>
                                <CopyButton
                                    value={command}
                                    label="command"
                                    size="xs"
                                />
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

export function CopyLatestList({
    databases,
    sourceLabel,
    onCopy,
}: {
    databases: CopyLatest[];
    sourceLabel: string;
    onCopy: (database: CopyLatest) => void;
}) {
    if (databases.length === 0) {
        return null;
    }

    return (
        <ul className="flex flex-col overflow-hidden rounded-xl border bg-card">
            {databases.map((database) => (
                <li
                    key={database.itemId}
                    className="flex flex-col gap-3 border-b px-4 py-3.5 last:border-b-0 sm:flex-row sm:items-center sm:px-5"
                >
                    <span className="flex min-w-0 flex-1 items-start gap-3">
                        <span
                            aria-hidden="true"
                            className="flex size-8 shrink-0 items-center justify-center rounded-[9px] border bg-card text-muted-foreground"
                        >
                            <Database className="size-4" />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="truncate type-label">
                                {database.label}
                            </span>
                            <span className="type-small text-muted-foreground">
                                {database.running ? (
                                    'Copying the latest data now. Its apps here show a maintenance page until it is in.'
                                ) : database.copiedAt ? (
                                    <>
                                        Copied{' '}
                                        <TimeAgo value={database.copiedAt} />.
                                        Changes made on {sourceLabel} since then
                                        aren't here yet.
                                    </>
                                ) : (
                                    'Not copied yet'
                                )}
                            </span>
                            {database.canRun && (
                                <span className="type-small text-muted-foreground">
                                    {database.estimate
                                        ? `${database.estimate} ${database.consequence}`
                                        : database.consequence}
                                </span>
                            )}
                        </span>
                    </span>
                    {database.canRun ? (
                        <ConfirmPopover
                            title="Copy the latest data?"
                            consequence={`Replaces the data in ${database.label} with what is on ${sourceLabel} now.${database.estimate ? ` ${database.estimate}` : ''} ${database.consequence}`}
                            confirmLabel="Copy latest data"
                            onConfirm={() => onCopy(database)}
                        >
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={database.running}
                            >
                                <RefreshCw aria-hidden="true" />
                                Copy latest data
                            </Button>
                        </ConfirmPopover>
                    ) : (
                        database.blocked && (
                            <span className="type-small text-muted-foreground sm:max-w-56 sm:text-right">
                                {database.blocked}
                            </span>
                        )
                    )}
                </li>
            ))}
        </ul>
    );
}

/**
 * The records the source's DNS has for the domain now: the ones to replace
 * with launchroom's below.
 */
function SourceRecords({
    records,
    sourceLabel,
}: {
    records: string[];
    sourceLabel: string;
}) {
    return (
        <div className="flex flex-col gap-1.5">
            <p className="type-small text-muted-foreground">
                At {sourceLabel} now, to replace:
            </p>
            <ul className="flex flex-col gap-1 rounded-lg bg-recessed px-3 py-2">
                {records.map((record) => (
                    <li
                        key={record}
                        className="type-mono-small [overflow-wrap:anywhere] text-muted-foreground"
                    >
                        {record}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * One hostname's switch (docs/notes 04 §8, PlanetScale's order): who serves
 * it now as two boxes, then check the app on its launchroom address, then
 * the records with copy buttons and a live wait until DNS points here.
 * Once it does, the card says so and the steps fold away.
 */
export function DomainCutoverCard({
    domain,
    source,
    sourceLabel,
    checked,
    onChecked,
    onCheckNow,
    checking = false,
}: {
    domain: Domain;
    source: App.Enums.Imports.ImportSourceKind;
    sourceLabel: string;
    /** The reader confirmed the app on its launchroom address. */
    checked: boolean;
    onChecked: (checked: boolean) => void;
    onCheckNow: () => void;
    checking?: boolean;
}) {
    const live = domain.state === 'live';
    const records = domain.records.map((record) => ({
        ...record,
        found: recordFound(record, domain.check),
    }));

    return (
        <article className="flex flex-col gap-5 rounded-xl border bg-card p-4 shadow-card sm:p-5">
            <header className="flex flex-col gap-0.5">
                <h3 className="truncate font-mono text-[15px] leading-6 font-medium">
                    {domain.hostname}
                </h3>
                <p className="truncate type-small text-muted-foreground">
                    {domain.service} in {domain.project}
                </p>
            </header>

            <TrafficSwitch
                hostname={domain.hostname}
                serving={live ? 'to' : 'from'}
                arrowLabel={live ? undefined : 'Switch with DNS'}
                from={{
                    media: <SourceLogo kind={source} size={32} />,
                    name: sourceLabel,
                    note: live
                        ? 'Keeps running until you turn it off there'
                        : undefined,
                }}
                to={{
                    media: <LaunchroomTile />,
                    name: 'launchroom',
                    address: domain.launchroomUrl
                        ? hostOf(domain.launchroomUrl)
                        : null,
                    note: checked
                        ? 'You checked it here'
                        : 'Ready on its launchroom address',
                }}
            />

            {live ? (
                <p className="flex items-center gap-2 type-body">
                    <CircleCheck
                        aria-hidden="true"
                        className="size-4 text-status-ok"
                    />
                    launchroom serves {domain.hostname}.
                </p>
            ) : (
                <ol className="flex flex-col gap-5">
                    <Step
                        number={1}
                        done={checked}
                        title="Check the app on its launchroom address"
                    >
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                            {domain.launchroomUrl && (
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={domain.launchroomUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Open launchroom address
                                        <ArrowUpRight aria-hidden="true" />
                                    </a>
                                </Button>
                            )}
                            <label className="inline-flex items-center gap-2 type-body">
                                <Checkbox
                                    checked={checked}
                                    onCheckedChange={(next) =>
                                        onChecked(next === true)
                                    }
                                />
                                It works there
                            </label>
                        </div>
                    </Step>
                    <Step
                        number={2}
                        done={false}
                        title="Point DNS here"
                        quiet={!checked}
                    >
                        <div className="flex flex-col gap-3">
                            {domain.dnsAtSource && (
                                <p className="type-small text-muted-foreground">
                                    {sourceLabel} hosts the DNS for this domain.
                                    Change the records there.
                                </p>
                            )}
                            {domain.dnsAtSource &&
                                domain.sourceRecords.length > 0 && (
                                    <SourceRecords
                                        records={domain.sourceRecords}
                                        sourceLabel={sourceLabel}
                                    />
                                )}
                            <DnsRecordTable records={records} />
                            {domain.state === 'switching' || checked ? (
                                <LiveWait
                                    className="py-5"
                                    status={`Waiting for ${domain.hostname} to point here`}
                                    hint={
                                        domain.check?.message ??
                                        'DNS changes usually show within minutes, sometimes up to a day.'
                                    }
                                    timeoutSeconds={600}
                                    fallback={
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={onCheckNow}
                                            disabled={checking}
                                        >
                                            <RefreshCw aria-hidden="true" />
                                            Check now
                                        </Button>
                                    }
                                />
                            ) : null}
                            {domain.check && (
                                <p className="type-small text-muted-foreground">
                                    Checked{' '}
                                    <TimeAgo value={domain.check.checkedAt} />
                                    {domain.check.nextCheckAt && (
                                        <>
                                            , next check at{' '}
                                            {clockTime(
                                                domain.check.nextCheckAt,
                                            )}
                                        </>
                                    )}
                                    .{' '}
                                    <button
                                        type="button"
                                        onClick={onCheckNow}
                                        disabled={checking}
                                        className="rounded-sm text-foreground underline underline-offset-4 hover:no-underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        Check now
                                    </button>
                                </p>
                            )}
                        </div>
                    </Step>
                </ol>
            )}
        </article>
    );
}

function Step({
    number,
    done,
    title,
    quiet = false,
    children,
}: {
    number: number;
    done: boolean;
    title: string;
    quiet?: boolean;
    children: ReactNode;
}) {
    return (
        <li className="flex gap-3">
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-6 shrink-0 items-center justify-center rounded-full border text-[11px] tabular-nums',
                    done
                        ? 'border-foreground bg-foreground text-background'
                        : 'text-muted-foreground',
                )}
            >
                {done ? <Check className="size-3" strokeWidth={3} /> : number}
            </span>
            <div
                className={cn(
                    'flex min-w-0 flex-1 flex-col gap-2.5 pt-0.5',
                    quiet && 'opacity-70',
                )}
            >
                <p className="type-label">
                    {title}
                    {done && <span className="sr-only"> (done)</span>}
                </p>
                {children}
            </div>
        </li>
    );
}

function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
}
