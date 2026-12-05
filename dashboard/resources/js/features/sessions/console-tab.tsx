import { usePage } from '@inertiajs/react';
import { Circle, LifeBuoy, Radio, SquareTerminal } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { EmptyState } from '@/components/patterns/empty-state';
import { LiveWait } from '@/components/patterns/live-wait';
import { MetaDivider } from '@/components/patterns/meta-line';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { RemoteAccessButton } from '@/features/remote-access/remote-access';
import { useNow } from '@/hooks/use-now';
import { cn } from '@/lib/utils';
import { endOnUnload, endSession, openSession } from './api';
import type { ServiceRef } from './api';
import { watchConnect } from './connect-watch';
import { DataTabHint } from './data-tab-hint';
import { clock, endSentence, shellLabel } from './format';
import { joinFailure } from './join-progress';
import { RecentSessions } from './recent-sessions';
import { SessionClient } from './session-client';
import { Terminal } from './terminal';
import type { TerminalHandle } from './terminal';
import { useTabData } from './use-tab-data';
import { ServiceActivityEvents } from '@/components/channel-events';

type Data = App.Data.Sessions.ConsoleTabData;
type Opened = App.Data.Sessions.OpenedSessionData;
type Recovery = App.Data.Sessions.RecoveryShellData;
/** A console in a running container, or a recovery shell in a copy of one that won't stay up. */
type Target = 'console' | 'recovery';

type Phase =
    | { kind: 'idle' }
    | { kind: 'connecting' }
    | { kind: 'live'; shell: string | null; since: number }
    | { kind: 'ended'; reason: string };

/** Show the idle hint this long before the idle timeout. */
const IDLE_HINT_SECONDS = 180;

/**
 * The Console tab (docs/08 §15): pick a replica and a shell, open a
 * terminal inside that container. While a replica's container won't stay
 * up it also offers a recovery shell: a copy without the app, volumes
 * read-only unless changes are allowed. The session ends when the tab, the
 * panel or the page goes away.
 */
export function ConsoleTab({
    dataHint = false,
    ...ref
}: ServiceRef & {
    /** A database: point at its Data tab. */
    dataHint?: boolean;
}) {
    const query = useTabData<Data>(ref, 'console');
    const data = query.data;

    if (query.isPending) {
        return <Skeleton className="h-64 w-full rounded-xl" />;
    }

    if (!data) {
        return (
            <EmptyState icon={SquareTerminal} title="Console unavailable">
                {query.error instanceof Error
                    ? query.error.message
                    : 'Try again in a moment.'}
            </EmptyState>
        );
    }

    return (
        <div className="flex flex-col gap-4">
            {dataHint && <DataTabHint {...ref} />}
            <ConsoleView
                serviceRef={ref}
                data={data}
                refresh={() => void query.refetch()}
            />
        </div>
    );
}

export function ConsoleView({
    serviceRef,
    data,
    refresh,
}: {
    serviceRef: ServiceRef;
    data: Data;
    refresh: () => void;
}) {
    const realtime = usePage().props.realtime;
    const [workload, setWorkload] = useState<string | null>(
        data.replicas[0]?.workload ?? null,
    );
    const [shell, setShell] = useState('');
    const [target, setTarget] = useState<Target>('console');
    const [rescue, setRescue] = useState<string | null>(
        data.recovery?.replicas[0]?.workload ?? null,
    );
    const [allowChanges, setAllowChanges] = useState(false);
    const [phase, setPhase] = useState<Phase>({ kind: 'idle' });
    const shellLabelId = useId();
    const [opened, setOpened] = useState<Opened | null>(null);
    const [error, setError] = useState<string | null>(null);
    const now = useNow(phase.kind === 'live');
    const lastInput = useRef(Date.now());
    const terminal = useRef<TerminalHandle>(null);
    const client = useRef<SessionClient | null>(null);
    const openedRef = useRef<Opened | null>(null);
    const unwatch = useRef<(() => void) | null>(null);
    const [attempt, setAttempt] = useState(0);
    // The attempt a session was requested for: mounting twice (dev
    // StrictMode) must not open two sessions.
    const requested = useRef(-1);
    const replica =
        data.replicas.find((r) => r.workload === workload) ??
        data.replicas[0] ??
        null;
    const recoveryReplicas = data.recovery?.replicas ?? [];
    const stuck =
        recoveryReplicas.find((r) => r.workload === rescue) ??
        recoveryReplicas[0] ??
        null;
    const chosen = target === 'recovery' ? stuck : replica;
    const stop = useCallback(() => {
        const current = client.current;
        client.current = null;
        unwatch.current?.();
        unwatch.current = null;

        if (current) {
            endOnUnload(openedRef.current?.id ?? '');
            current.close();
        }
    }, []);

    // End the session with the tab, the panel or the page.
    useEffect(() => {
        window.addEventListener('pagehide', stop);

        return () => {
            window.removeEventListener('pagehide', stop);
            stop();
        };
    }, [stop]);

    const connect = useCallback(
        async (cols: number, rows: number) => {
            setError(null);

            try {
                const session = await openSession(serviceRef, target, {
                    workload: chosen?.workload ?? null,
                    shell: shell === '' ? null : shell,
                    cols,
                    rows,
                    ...(target === 'recovery' ? { allowChanges } : {}),
                });
                openedRef.current = session;
                setOpened(session);
                lastInput.current = Date.now();

                const live = new SessionClient(
                    session,
                    {
                        onStarted: (started) => {
                            unwatch.current?.();
                            unwatch.current = null;
                            setPhase({
                                kind: 'live',
                                shell: started ?? session.shell,
                                since: Date.now(),
                            });
                            terminal.current?.focus();
                        },
                        onOutput: (bytes) => terminal.current?.write(bytes),
                        onExit: (code) =>
                            terminal.current?.write(
                                `\r\n\x1b[90m[exited${code === null ? '' : ` with code ${code}`}]\x1b[0m\r\n`,
                            ),
                        onEnd: (reason, message) => {
                            unwatch.current?.();
                            unwatch.current = null;
                            client.current = null;
                            setPhase({
                                kind: 'ended',
                                reason: message ?? endSentence(reason),
                            });
                            refresh();
                        },
                        // The browser's own join failed: the session never
                        // started, so it is ended and can be tried again.
                        onJoinFailed: (message) => {
                            unwatch.current?.();
                            unwatch.current = null;
                            client.current = null;
                            void endSession(session.id).catch(() => undefined);
                            setError(message);
                            setPhase({ kind: 'idle' });
                            refresh();
                        },
                    },
                    () => ({
                        t: 'hello',
                        ...(terminal.current?.size() ?? { cols, rows }),
                    }),
                );
                client.current = live;
                // A server that can't start the console (no shell, a
                // refusal, offline) says so here instead of "Connecting…".
                unwatch.current = watchConnect(
                    session.id,
                    (seconds) =>
                        joinFailure(
                            live.progress(),
                            session.replica.serverName,
                            seconds,
                        ),
                    (message) => {
                        client.current = null;
                        live.close();
                        setError(message);
                        setPhase({ kind: 'idle' });
                        refresh();
                    },
                );
                await live.connect(realtime);
            } catch (failure) {
                const message =
                    failure instanceof Error
                        ? failure.message
                        : target === 'recovery'
                          ? 'The recovery shell couldn’t be opened.'
                          : 'The console couldn’t be opened.';

                setError(message);
                setPhase({ kind: 'idle' });
            }
        },
        [
            chosen?.workload,
            target,
            allowChanges,
            shell,
            serviceRef,
            realtime,
            refresh,
        ],
    );

    const end = () => {
        stop();
        setPhase({ kind: 'ended', reason: 'You ended the session.' });
        refresh();
    };

    const elapsed = phase.kind === 'live' ? (now - phase.since) / 1000 : 0;
    const idleLeft = opened
        ? opened.idleSeconds - (now - lastInput.current) / 1000
        : Infinity;
    const showTerminal =
        phase.kind === 'connecting' ||
        phase.kind === 'live' ||
        phase.kind === 'ended';

    return (
        <div className="flex flex-col gap-8">
            <ServiceActivityEvents
                environment={serviceRef.environment}
                service={serviceRef.service}
                topic="sessions"
                onChange={refresh}
            />
            {phase.kind === 'idle' && (
                <div className="flex flex-col gap-4">
                    {data.recovery &&
                        (data.recovery.available ||
                            data.recovery.unavailableReason !== null) && (
                            <RecoveryCard
                                recovery={data.recovery}
                                value={stuck?.workload ?? null}
                                onChange={setRescue}
                                allowChanges={allowChanges}
                                onAllowChanges={setAllowChanges}
                                error={target === 'recovery' ? error : null}
                                onOpen={() => {
                                    setTarget('recovery');
                                    setAttempt((n) => n + 1);
                                    setPhase({ kind: 'connecting' });
                                }}
                            />
                        )}
                    {!data.available ? (
                        <EmptyState
                            icon={SquareTerminal}
                            title="No console right now"
                            variant="framed"
                        >
                            {data.unavailableReason}
                        </EmptyState>
                    ) : (
                        <div className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card">
                            <div className="flex flex-col gap-1">
                                <p className="type-heading">Open a console</p>
                                <p className="type-small text-muted-foreground">
                                    Opens a terminal inside your running app. It
                                    closes after {data.idleMinutes} minutes
                                    without input, and after {data.maxMinutes}{' '}
                                    minutes at most.
                                </p>
                            </div>
                            <ReplicaPicker
                                replicas={data.replicas}
                                value={replica?.workload ?? null}
                                onChange={setWorkload}
                            />
                            <div className="flex flex-wrap items-end gap-3">
                                <div className="flex flex-col gap-1.5">
                                    <span
                                        id={shellLabelId}
                                        className="type-label text-muted-foreground"
                                    >
                                        Shell
                                    </span>
                                    <Select
                                        value={shell === '' ? 'auto' : shell}
                                        onValueChange={(value) =>
                                            setShell(
                                                value === 'auto' ? '' : value,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            className="w-40"
                                            size="sm"
                                            aria-labelledby={shellLabelId}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {data.shells.map((option) => (
                                                <SelectItem
                                                    key={option || 'auto'}
                                                    value={
                                                        option === ''
                                                            ? 'auto'
                                                            : option
                                                    }
                                                >
                                                    {shellLabel(option)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <Button
                                    onClick={() => {
                                        setTarget('console');
                                        setAttempt((n) => n + 1);
                                        setPhase({ kind: 'connecting' });
                                    }}
                                >
                                    <SquareTerminal aria-hidden="true" />
                                    {error ? 'Try again' : 'Open console'}
                                </Button>
                                <RemoteAccessButton
                                    serviceRef={serviceRef}
                                    kind="ssh"
                                />
                                {data.record && (
                                    <span className="flex items-center gap-1.5 type-small text-muted-foreground">
                                        <Radio
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                        This session is recorded
                                    </span>
                                )}
                            </div>
                            {error && target === 'console' && (
                                <p className="type-small text-status-error">
                                    {error}
                                </p>
                            )}
                        </div>
                    )}
                </div>
            )}

            {showTerminal && (
                <div className="flex flex-col gap-2.5">
                    <div className="relative">
                        <Terminal
                            key={attempt}
                            ref={terminal}
                            className={cn(
                                'h-[min(60vh,520px)]',
                                phase.kind === 'connecting' && 'invisible',
                            )}
                            disabled={phase.kind !== 'live'}
                            onMounted={(cols, rows) => {
                                if (
                                    phase.kind === 'connecting' &&
                                    requested.current !== attempt
                                ) {
                                    requested.current = attempt;
                                    void connect(cols, rows);
                                }
                            }}
                            onData={(text) => {
                                lastInput.current = Date.now();
                                client.current?.input(text);
                            }}
                            onResize={(cols, rows) =>
                                client.current?.resize(cols, rows)
                            }
                        />
                        {phase.kind === 'connecting' && (
                            <LiveWait
                                className="absolute inset-0 justify-center"
                                status={
                                    target === 'recovery'
                                        ? `Starting a recovery copy of ${chosen?.label.toLowerCase() ?? 'the replica'}${chosen ? ` on ${chosen.serverName}` : ''}…`
                                        : `Connecting to ${chosen?.label.toLowerCase() ?? 'the replica'}${chosen ? ` on ${chosen.serverName}` : ''}…`
                                }
                                hint={
                                    target === 'recovery'
                                        ? 'Usually a few seconds.'
                                        : 'Usually a second or two.'
                                }
                                timeoutSeconds={20}
                                fallback={
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={end}
                                    >
                                        Cancel
                                    </Button>
                                }
                            />
                        )}
                    </div>
                    {phase.kind === 'live' && (
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 type-small text-muted-foreground">
                            <span className="flex items-center gap-1.5 text-foreground">
                                <Circle
                                    aria-hidden="true"
                                    className="size-2 fill-status-ok text-status-ok"
                                />
                                Connected
                            </span>
                            <span>
                                {shellLabel(phase.shell)} in{' '}
                                {target === 'recovery'
                                    ? 'a recovery copy of '
                                    : ''}
                                {opened?.replica.label.toLowerCase()} on{' '}
                                {opened?.replica.serverName}
                            </span>
                            {target === 'recovery' && (
                                <span>
                                    {allowChanges
                                        ? 'Volumes can be changed'
                                        : 'Volumes are read-only'}
                                </span>
                            )}
                            <span className="tabular-nums">
                                {clock(elapsed)}
                            </span>
                            {idleLeft < IDLE_HINT_SECONDS && (
                                <span className="text-status-progress">
                                    Ends in{' '}
                                    {Math.max(1, Math.ceil(idleLeft / 60))} min
                                    without input
                                </span>
                            )}
                            <Button
                                variant="ghost"
                                size="sm"
                                className="ml-auto"
                                onClick={end}
                            >
                                End session
                            </Button>
                        </div>
                    )}
                    {phase.kind === 'ended' && (
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 type-small text-muted-foreground">
                            <span className="flex items-center gap-1.5 text-foreground">
                                <span
                                    aria-hidden="true"
                                    className="size-2 rounded-full border border-status-idle"
                                />
                                Session ended
                            </span>
                            <span>{phase.reason}</span>
                            <Button
                                variant="outline"
                                size="sm"
                                className="ml-auto"
                                onClick={() => {
                                    setOpened(null);
                                    setPhase({ kind: 'idle' });
                                }}
                            >
                                <SquareTerminal aria-hidden="true" />
                                {target === 'recovery'
                                    ? 'Back to the console'
                                    : 'Open a new console'}
                            </Button>
                        </div>
                    )}
                </div>
            )}

            <RecentSessions
                sessions={[
                    ...data.sessions,
                    ...(data.recovery?.sessions ?? []),
                ].sort((a, b) => b.openedAt.localeCompare(a.openedAt))}
                onChanged={refresh}
            />
        </div>
    );
}

/**
 * Offered while a replica's container won't stay up (OD9): a copy of it with
 * the same image, variables and volumes, without the app running.
 */
function RecoveryCard({
    recovery,
    value,
    onChange,
    allowChanges,
    onAllowChanges,
    error,
    onOpen,
}: {
    recovery: Recovery;
    value: string | null;
    onChange: (workload: string) => void;
    allowChanges: boolean;
    onAllowChanges: (allow: boolean) => void;
    error: string | null;
    onOpen: () => void;
}) {
    return (
        <div className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card">
            <div className="flex flex-col gap-1">
                <p className="type-heading">Open a recovery shell</p>
                <p className="type-small text-muted-foreground">
                    This service’s container won’t stay up. A recovery shell
                    starts a copy of it with the same image, variables and
                    volumes, without starting your app, so you can look around.
                    Volumes are read-only unless you allow changes.
                </p>
            </div>
            {!recovery.available ? (
                <p className="type-small text-muted-foreground">
                    {recovery.unavailableReason}
                </p>
            ) : (
                <>
                    <ReplicaPicker
                        replicas={recovery.replicas}
                        value={value}
                        onChange={onChange}
                    />
                    <label className="flex items-start gap-3">
                        <Switch
                            checked={allowChanges}
                            disabled={recovery.changesNeedStop}
                            onCheckedChange={onAllowChanges}
                            aria-describedby="recovery-changes-hint"
                        />
                        <span className="flex flex-col">
                            <span className="type-body">
                                Allow changes to volumes
                            </span>
                            <span
                                id="recovery-changes-hint"
                                className="type-small text-muted-foreground"
                            >
                                {recovery.changesNeedStop
                                    ? 'The container still runs between restarts, so its data stays read-only. Stop the service first to allow changes.'
                                    : 'Recorded in the audit log.'}
                            </span>
                        </span>
                    </label>
                    <div>
                        <Button variant="outline" onClick={onOpen}>
                            <LifeBuoy aria-hidden="true" />
                            {error ? 'Try again' : 'Open recovery shell'}
                        </Button>
                    </div>
                    {error && (
                        <p className="type-small text-status-error">{error}</p>
                    )}
                </>
            )}
        </div>
    );
}

function ReplicaPicker({
    replicas,
    value,
    onChange,
}: {
    replicas: App.Data.Sessions.SessionReplicaData[];
    value: string | null;
    onChange: (workload: string) => void;
}) {
    const labelId = useId();

    if (replicas.length <= 1) {
        const only = replicas[0];

        return only ? (
            <p className="type-small text-muted-foreground">
                Replica: {only.label} on{' '}
                <span className="text-foreground">{only.serverName}</span>
            </p>
        ) : null;
    }

    return (
        <div className="flex flex-col gap-1.5">
            <span id={labelId} className="type-label text-muted-foreground">
                Replica
            </span>
            <div
                role="radiogroup"
                aria-labelledby={labelId}
                className="flex flex-wrap gap-2"
            >
                {replicas.map((replica) => {
                    const selected = replica.workload === value;

                    return (
                        <button
                            key={replica.workload}
                            type="button"
                            role="radio"
                            aria-checked={selected}
                            onClick={() => onChange(replica.workload)}
                            className={cn(
                                'flex items-center gap-2 rounded-md border px-3 py-1.5 type-small transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none',
                                selected
                                    ? 'border-foreground bg-background text-foreground'
                                    : 'border-border text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <span className="font-medium">{replica.label}</span>
                            <MetaDivider />
                            <span>{replica.serverName}</span>
                            {replica.phase === 'unhealthy' && (
                                <span className="text-status-progress">
                                    unhealthy
                                </span>
                            )}
                            {(replica.phase === 'exited' ||
                                replica.phase === 'failed') && (
                                <span className="text-status-error">
                                    not running
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
