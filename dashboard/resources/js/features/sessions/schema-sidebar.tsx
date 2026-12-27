import { Search, Table2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { rowCount } from './format';
import type { DataResult } from './result-types';

type Run = (command: Record<string, unknown>) => Promise<DataResult>;

export type Selection =
    | {
          kind: 'table';
          schema: string;
          name: string;
          rows?: number;
          estimate?: boolean;
      }
    | { kind: 'key'; key: string }
    | null;

/** The tables or collections, and whether their exact counts are still coming. */
export type SchemaList = {
    result: DataResult | null;
    counting: boolean;
    /** The list is there, the counts didn't make it. */
    countsFailed: boolean;
    reload: () => void;
};

/**
 * The schema (tables or collections), loaded once per session. With
 * `countsLater` (the server supports it, D169) the names come first and
 * the row counts follow in a second answer, so a busy database still
 * shows its tables.
 */
export function useSchema(
    run: Run,
    enabled: boolean,
    countsLater: boolean,
): SchemaList {
    const [attempt, setAttempt] = useState(0);
    const [state, setState] = useState<Omit<SchemaList, 'reload'>>({
        result: null,
        counting: false,
        countsFailed: false,
    });

    useEffect(() => {
        if (!enabled) {
            return;
        }

        let alive = true;
        const load = async () => {
            if (countsLater) {
                const names = await run({
                    command: 'schema',
                    skipCounts: true,
                });

                if (!alive) {
                    return;
                }

                const ok = names.status === 'ok';
                setState({ result: names, counting: ok, countsFailed: false });

                if (!ok) {
                    return;
                }
            }

            const full = await run({ command: 'schema' });

            if (!alive) {
                return;
            }

            setState((previous) =>
                countsLater && full.status !== 'ok'
                    ? { ...previous, counting: false, countsFailed: true }
                    : { result: full, counting: false, countsFailed: false },
            );
        };
        void load();

        return () => {
            alive = false;
        };
    }, [run, enabled, countsLater, attempt]);

    const reload = useCallback(() => {
        setState({ result: null, counting: false, countsFailed: false });
        setAttempt((n) => n + 1);
    }, []);

    return { ...state, reload };
}

/** The selected table with the newest count the list has for it. */
export function tableOf<T extends { schema: string; name: string }>(
    table: T,
    list: SchemaList,
): T & { rows?: number; estimate?: boolean } {
    const item = list.result?.schema?.groups
        .find((group) => group.name === table.schema)
        ?.items.find((entry) => entry.name === table.name);

    return item
        ? { ...table, rows: item.rows, estimate: item.estimate }
        : table;
}

/** The database didn't answer within the time limit. */
export function SlowNote({
    what,
    onRetry,
}: {
    /** "The list of tables", "These rows". */
    what: string;
    onRetry: () => void;
}) {
    return (
        <div
            role="status"
            className="flex flex-col items-start gap-2 rounded-lg border bg-recessed px-3 py-3 type-small"
        >
            <p className="text-foreground">The database is busy</p>
            <p className="text-muted-foreground">
                {what} didn’t load in time. A cleanup, a backup or heavy queries
                can cause this.
            </p>
            <Button size="sm" variant="outline" onClick={onRetry}>
                Retry
            </Button>
        </div>
    );
}

export function SidebarFilter({
    value,
    onChange,
    label,
    placeholder,
}: {
    value: string;
    onChange: (v: string) => void;
    label: string;
    placeholder: string;
}) {
    return (
        <div className="relative">
            <Search
                aria-hidden="true"
                className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-faint"
            />
            <Input
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-label={label}
                placeholder={placeholder}
                className="h-8 pl-8 type-small"
            />
        </div>
    );
}

export function SchemaSidebar({
    noun,
    list,
    selection,
    onSelect,
}: {
    noun: string;
    list: SchemaList;
    selection: Selection;
    onSelect: (s: Selection) => void;
}) {
    const [filter, setFilter] = useState('');
    const { result, counting, countsFailed, reload } = list;

    const groups = useMemo(() => {
        const needle = filter.trim().toLowerCase();

        return (result?.schema?.groups ?? [])
            .map((group) => ({
                ...group,
                items: group.items.filter((item) =>
                    item.name.toLowerCase().includes(needle),
                ),
            }))
            .filter((group) => group.items.length > 0);
    }, [result, filter]);

    return (
        <>
            <SidebarFilter
                value={filter}
                onChange={setFilter}
                label={`Filter ${noun}s`}
                placeholder={`Filter ${noun}s`}
            />
            {result === null ? (
                <Skeleton className="h-40 rounded-lg" />
            ) : result.timedOut ? (
                <SlowNote what={`The list of ${noun}s`} onRetry={reload} />
            ) : result.status !== 'ok' ? (
                <p className="type-small text-status-error">{result.message}</p>
            ) : groups.length === 0 ? (
                <p className="px-1 py-2 type-small text-muted-foreground">
                    {filter ? `No ${noun} matches.` : `No ${noun}s yet.`}
                </p>
            ) : (
                <>
                    {counting ? (
                        <p className="flex items-center gap-1.5 px-2 type-small text-muted-foreground">
                            <Spinner className="size-3" />
                            Counting rows
                        </p>
                    ) : (
                        countsFailed && (
                            <p className="px-2 type-small text-muted-foreground">
                                Counting the rows took too long.{' '}
                                <button
                                    type="button"
                                    onClick={reload}
                                    className="text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                >
                                    Retry
                                </button>
                            </p>
                        )
                    )}
                    <nav
                        aria-label={`${noun[0].toUpperCase()}${noun.slice(1)}s`}
                        className="flex max-h-[min(60vh,560px)] flex-col gap-3 overflow-y-auto"
                    >
                        {groups.map((group) => (
                            <div
                                key={group.name}
                                className="flex flex-col gap-0.5"
                            >
                                <p className="px-2 type-small text-faint">
                                    {group.name}
                                </p>
                                {group.items.map((item) => {
                                    const active =
                                        selection?.kind === 'table' &&
                                        selection.schema === group.name &&
                                        selection.name === item.name;

                                    return (
                                        <button
                                            key={item.name}
                                            type="button"
                                            aria-current={
                                                active ? 'true' : undefined
                                            }
                                            onClick={() =>
                                                onSelect({
                                                    kind: 'table',
                                                    schema: group.name,
                                                    name: item.name,
                                                    rows: item.rows,
                                                    estimate: item.estimate,
                                                })
                                            }
                                            className={cn(
                                                'flex items-center gap-2 rounded-md px-2 py-1.5 text-left type-small transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none',
                                                active
                                                    ? 'bg-hover text-foreground'
                                                    : 'text-muted-foreground hover:bg-hover hover:text-foreground',
                                            )}
                                        >
                                            <Table2
                                                aria-hidden="true"
                                                className="size-3.5 shrink-0"
                                            />
                                            <span className="min-w-0 flex-1 truncate">
                                                {item.name}
                                            </span>
                                            {item.kind !== 'table' &&
                                                item.kind !== 'collection' && (
                                                    <span className="text-faint">
                                                        {item.kind.replace(
                                                            '_',
                                                            ' ',
                                                        )}
                                                    </span>
                                                )}
                                            {item.rows !== undefined && (
                                                <span
                                                    className="shrink-0 text-faint tabular-nums"
                                                    title={`${rowCount(item.rows, item.estimate, true)} rows`}
                                                >
                                                    {rowCount(
                                                        item.rows,
                                                        item.estimate,
                                                    )}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        ))}
                    </nav>
                </>
            )}
        </>
    );
}
