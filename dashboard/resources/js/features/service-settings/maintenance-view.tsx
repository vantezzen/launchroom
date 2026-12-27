import { RefreshCw, X } from 'lucide-react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes, formatCompact, plural, relativeTime } from '@/lib/format';

type Maintenance = App.Data.Databases.DatabaseMaintenanceData;
type Run = App.Data.Databases.DatabaseMaintenanceRunData;
export type MaintenanceTable = App.Data.Databases.DatabaseTableData;

/** Tables before "Show more". */
const FIRST = 8;

/** Below this, giving space back isn't worth locking a table for. */
const WORTH_BYTES = 16 * 1024 * 1024;

/** "events", or "stats.events" outside the schema everything is in. */
function tableName(table: { schema: string; name: string }): string {
    return table.schema === 'public'
        ? table.name
        : `${table.schema}.${table.name}`;
}

function runTable(run: Run): string {
    return (run.table ?? '').replace(/^public\./, '');
}

function isWorking(run: Run | null): boolean {
    return run !== null && ['pending', 'leased'].includes(run.status);
}

function runTone(run: Run): StatusState {
    switch (run.status) {
        case 'succeeded':
            return 'active';
        case 'failed':
            return 'failed';
        case 'cancelled':
            return 'idle';
        default:
            return 'progress';
    }
}

function runLabel(run: Run): string {
    const full = run.action === 'vacuum_full';
    const table = runTable(run);

    if (run.cancelling) {
        return 'Stopping';
    }

    switch (run.status) {
        case 'succeeded':
            return full ? `Rewrote ${table}` : 'Cleaned up';
        case 'failed':
            return full
                ? `${table} wasn’t rewritten`
                : 'The clean up didn’t finish';
        case 'cancelled':
            return full ? `Stopped rewriting ${table}` : 'Clean up stopped';
        default:
            return full ? `Rewriting ${table}` : 'Cleaning up';
    }
}

function runDetail(run: Run): string | null {
    if (run.message !== null) {
        return run.message;
    }

    if (isWorking(run)) {
        return run.action === 'vacuum_full'
            ? 'Queries on this table wait until it’s done. Stopping leaves the table as it was.'
            : 'Your app keeps working meanwhile. On a large database this can take an hour or more.';
    }

    if (
        run.status !== 'succeeded' ||
        run.beforeBytes === null ||
        run.afterBytes === null
    ) {
        return null;
    }

    const freed = run.beforeBytes - run.afterBytes;

    if (run.action === 'vacuum_full') {
        return freed > 0
            ? `${formatBytes(freed)} went back to the disk: the table took ${formatBytes(run.beforeBytes)} and now takes ${formatBytes(run.afterBytes)}.`
            : `The table still takes ${formatBytes(run.afterBytes)}, so it had nothing to give back.`;
    }

    return freed > 1024 * 1024
        ? `${formatBytes(freed)} went back to the disk, and the space of deleted rows can be used again.`
        : 'The space of deleted rows can be used again. The database takes the same room on the disk as before.';
}

function RunBlock({
    run,
    busy,
    onCancel,
}: {
    run: Run;
    busy: boolean;
    onCancel: () => void;
}) {
    const detail = runDetail(run);

    return (
        <div
            role="status"
            className="flex flex-wrap items-start justify-between gap-3 px-5 py-4"
        >
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <Status
                    state={runTone(run)}
                    label={runLabel(run)}
                    detail={
                        run.finishedAt !== null
                            ? relativeTime(run.finishedAt)
                            : undefined
                    }
                />
                {detail && (
                    <p className="type-small break-words text-muted-foreground">
                        {run.finishedAt === null &&
                            run.startedAt !== null &&
                            `Started ${relativeTime(run.startedAt)}. `}
                        {detail}
                    </p>
                )}
            </div>
            {isWorking(run) && !run.cancelling && (
                <Button
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    onClick={onCancel}
                >
                    <X aria-hidden="true" />
                    Stop
                </Button>
            )}
        </div>
    );
}

/** The table's size against the largest one, with the part deleted rows hold hatched. */
function TableBar({
    table,
    largest,
}: {
    table: MaintenanceTable;
    largest: number;
}) {
    const width = largest > 0 ? (table.totalBytes / largest) * 100 : 0;
    const spare =
        table.totalBytes > 0
            ? Math.min(
                  100,
                  ((table.reclaimableBytes ?? 0) / table.totalBytes) * 100,
              )
            : 0;

    return (
        <span
            aria-hidden="true"
            className="block h-1.5 w-full overflow-hidden rounded-full bg-hover"
        >
            <span
                className="flex h-full overflow-hidden rounded-full"
                style={{ width: `${Math.max(width, 1)}%` }}
            >
                <span
                    className="h-full bg-foreground/70"
                    style={{ width: `${100 - spare}%` }}
                />
                <span
                    className="h-full"
                    style={{
                        width: `${spare}%`,
                        backgroundImage:
                            'repeating-linear-gradient(135deg, var(--status-progress) 0 2px, transparent 2px 4px)',
                    }}
                />
            </span>
        </span>
    );
}

function TableRow({
    table,
    largest,
    freeBytes,
    serverName,
    disabled,
    onGiveBack,
}: {
    table: MaintenanceTable;
    largest: number;
    freeBytes: number | null;
    serverName: string;
    disabled: boolean;
    onGiveBack: () => void | Promise<unknown>;
}) {
    const name = tableName(table);
    const spare = table.reclaimableBytes ?? 0;
    const worth = spare >= WORTH_BYTES;

    return (
        <li className="flex flex-col gap-2.5 px-5 py-4">
            <div className="flex items-baseline justify-between gap-4">
                <span
                    className="min-w-0 truncate type-body font-medium"
                    title={name}
                >
                    {name}
                </span>
                <span className="shrink-0 type-body tabular-nums">
                    {formatBytes(table.totalBytes)}
                </span>
            </div>
            <TableBar table={table} largest={largest} />
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <p className="min-w-0 type-small text-muted-foreground tabular-nums">
                    {formatCompact(table.liveRows)}{' '}
                    {table.liveRows === 1 ? 'row' : 'rows'}
                    {table.deadRows > 0 &&
                        `, ${formatCompact(table.deadRows)} deleted but not cleaned up`}
                    {worth && `. About ${formatBytes(spare)} can be freed`}
                </p>
                {worth && (
                    <ConfirmPopover
                        title={`Free up unused space in ${name}?`}
                        body={
                            <dl className="flex flex-col gap-1 type-small tabular-nums">
                                {[
                                    [
                                        'Space freed',
                                        `about ${formatBytes(spare)}`,
                                    ],
                                    [
                                        'Temporary space needed',
                                        `up to ${formatBytes(table.fullNeedsBytes)}`,
                                    ],
                                    [
                                        `Free on ${serverName}`,
                                        freeBytes === null
                                            ? 'not known'
                                            : formatBytes(freeBytes),
                                    ],
                                ].map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="flex justify-between gap-4"
                                    >
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd>{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        }
                        consequence={`The table is written again without the gaps. Until that’s done, every query that reads or changes ${name} waits, so your app may stop responding. On large tables this can take many minutes.`}
                        confirmLabel="Lock and rewrite"
                        onConfirm={onGiveBack}
                    >
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={disabled || table.fits === false}
                        >
                            Free up disk space
                        </Button>
                    </ConfirmPopover>
                )}
            </div>
            {table.reclaimableBytes === null &&
                table.totalBytes >= WORTH_BYTES &&
                table.deadRows > 0 && (
                    <p className="type-small text-muted-foreground">
                        Clean up first to see how much space can be freed.
                    </p>
                )}
            {worth && table.fits === false && (
                <p className="type-small text-muted-foreground">
                    This needs up to {formatBytes(table.fullNeedsBytes)} free
                    for the new copy, and {serverName} has{' '}
                    {formatBytes(freeBytes)}. Free some space there first, or
                    start with a smaller table.
                </p>
            )}
        </li>
    );
}

/**
 * Maintenance of a managed database (D169, docs/08 §16.1): the newest
 * cleanup, how large the database is, and its tables with what deleted
 * rows still hold. Pure: the page around it loads and posts.
 */
export function MaintenanceView({
    data,
    busy,
    onMeasure,
    onCleanUp,
    onGiveBack,
    onCancel,
}: {
    data: Maintenance;
    /** A request is on its way. */
    busy: boolean;
    onMeasure: () => void;
    onCleanUp: () => void;
    onGiveBack: (table: MaintenanceTable) => void | Promise<unknown>;
    onCancel: () => void;
}) {
    const [all, setAll] = useState(false);
    const working = isWorking(data.run);
    const measured = data.measuredAt !== null;
    const blocked = busy || working || data.unavailable !== null;
    const tables = all ? data.tables : data.tables.slice(0, FIRST);
    const largest = Math.max(0, ...data.tables.map((t) => t.totalBytes));

    return (
        <>
            {data.unavailable && (
                <Callout title="Can’t clean up right now">
                    {data.unavailable}
                </Callout>
            )}

            {data.run && (
                <SettingsCard>
                    <RunBlock run={data.run} busy={busy} onCancel={onCancel} />
                </SettingsCard>
            )}

            <SettingsCard setting="maintenance-clean-up">
                <SettingsRow
                    label="Size"
                    description={
                        data.freeBytes !== null
                            ? `${data.serverName} has ${formatBytes(data.freeBytes)} free${data.diskBytes !== null ? ` of ${formatBytes(data.diskBytes)}` : ''}`
                            : undefined
                    }
                    inline
                >
                    {measured ? (
                        <span className="type-body tabular-nums">
                            {formatBytes(data.databaseBytes)}
                        </span>
                    ) : data.measuring ? (
                        <Skeleton className="h-4 w-16" />
                    ) : (
                        <span className="type-small text-muted-foreground">
                            Not measured yet
                        </span>
                    )}
                </SettingsRow>
                <SettingsRow
                    label="Clean up"
                    description={`Lets ${data.engineLabel} use the space of deleted rows again and updates its statistics (VACUUM ANALYZE). Your app keeps working. The database usually takes the same room on the disk afterwards.`}
                >
                    <Button
                        variant="outline"
                        disabled={blocked}
                        onClick={onCleanUp}
                    >
                        Clean up
                    </Button>
                </SettingsRow>
            </SettingsCard>

            <SettingsCard
                setting="maintenance-tables"
                title="Tables"
                description="The striped part is space that deleted rows still hold (estimate)."
                actions={
                    <Button
                        size="sm"
                        variant="ghost"
                        disabled={blocked || data.measuring}
                        onClick={onMeasure}
                    >
                        {data.measuring ? (
                            <Spinner />
                        ) : (
                            <RefreshCw aria-hidden="true" />
                        )}
                        {data.measuring ? 'Measuring' : 'Measure again'}
                    </Button>
                }
                footer={
                    data.measuredAt !== null
                        ? `Measured ${relativeTime(data.measuredAt)}${data.tableCount > data.tables.length ? `. Shows the ${data.tables.length} largest of ${data.tableCount} tables` : ''}`
                        : undefined
                }
            >
                {data.measureError !== null && (
                    <SettingsBody>
                        <p className="type-small text-muted-foreground">
                            The tables couldn’t be measured: {data.measureError}
                        </p>
                    </SettingsBody>
                )}
                {tables.length > 0 ? (
                    <ul className="divide-y">
                        {tables.map((table) => (
                            <TableRow
                                key={`${table.schema}.${table.name}`}
                                table={table}
                                largest={largest}
                                freeBytes={data.freeBytes}
                                serverName={data.serverName}
                                disabled={blocked}
                                onGiveBack={() => onGiveBack(table)}
                            />
                        ))}
                    </ul>
                ) : data.measuring ? (
                    <div
                        aria-label="Measuring the tables"
                        className="flex flex-col gap-4 px-5 py-4"
                    >
                        {[80, 45, 25].map((width) => (
                            <Skeleton
                                key={width}
                                className="h-4"
                                style={{ width: `${width}%` }}
                            />
                        ))}
                    </div>
                ) : (
                    <SettingsBody>
                        <p className="type-body text-muted-foreground">
                            {measured
                                ? 'This database has no tables yet.'
                                : data.awake
                                  ? 'The tables haven’t been measured yet.'
                                  : 'The database is asleep. Measuring wakes it up.'}
                        </p>
                    </SettingsBody>
                )}
                {data.tables.length > tables.length && (
                    <button
                        type="button"
                        onClick={() => setAll(true)}
                        className="w-full px-5 py-3 text-left type-small text-muted-foreground hover:bg-hover hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none focus-visible:ring-inset"
                    >
                        Show{' '}
                        {plural(
                            data.tables.length - tables.length,
                            'more table',
                        )}
                    </button>
                )}
            </SettingsCard>
        </>
    );
}
