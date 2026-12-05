import { Link } from '@inertiajs/react';
import { Play } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { StatusPill } from '@/components/status';
import { Button } from '@/components/ui/button';
import { startRun } from '@/features/commands/api';
import type { Run } from '@/features/commands/api';
import {
    outcome,
    runStatus,
    shortRunDuration,
    timeoutLabel,
} from '@/features/commands/format';
import { useRun } from '@/features/commands/use-run';
import services from '@/routes/projects/services';
import { IconTile } from './section';
import type { SettingsContext } from './settings-context';

/**
 * Run now (D131): the cron's own command once, now, in the live version
 * with its variables, volumes and timeout (a one-off command run, D105). It
 * shows here while it runs, in the cron's recent runs and in Commands. The
 * schedule goes on unchanged.
 */
export function RunNowCard({
    context,
    timeoutSeconds,
}: {
    context: SettingsContext;
    /** The saved timeout; Run now stops after it, at most after an hour. */
    timeoutSeconds: number | null;
}) {
    const [project, environment, service] = context.route;
    const [started, setStarted] = useState<Run | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const run = async () => {
        setBusy(true);
        setError(null);

        try {
            setStarted(
                await startRun(
                    { project, environment, service },
                    { scheduled: true },
                ),
            );
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <RunNowView
            canRun={context.canRun === true}
            live={context.node.status.deploymentId !== null}
            timeoutSeconds={timeoutSeconds}
            busy={busy}
            error={error}
            onRun={run}
            commandsHref={
                services.show({
                    project,
                    environment,
                    service,
                    tab: 'commands',
                }).url
            }
            outcome={(href) =>
                started && (
                    <LiveOutcome
                        key={started.id}
                        initial={started}
                        commandsHref={href}
                    />
                )
            }
        />
    );
}

/** The card itself, without the requests (also the gallery's). */
export function RunNowView({
    canRun,
    live,
    timeoutSeconds,
    busy,
    error,
    onRun,
    commandsHref,
    outcome: renderOutcome,
}: {
    canRun: boolean;
    live: boolean;
    timeoutSeconds: number | null;
    busy: boolean;
    error: string | null;
    onRun: () => void;
    commandsHref: string;
    outcome: (commandsHref: string) => ReactNode;
}) {
    const reason = !canRun
        ? 'Your role can’t run commands.'
        : !live
          ? 'Deploy this cron first.'
          : null;
    const limit = timeoutLabel(Math.min(timeoutSeconds ?? 3600, 3600));

    return (
        <SettingsCard setting="schedule-run-now">
            <SettingsRow
                media={
                    <IconTile>
                        <Play />
                    </IconTile>
                }
                label="Run now"
                description={`Runs the command once in the live version, with this job’s variables and volumes. It stops after ${limit}. The schedule goes on as before.`}
            >
                <ReasonHint reason={reason} align="end">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={reason !== null || busy}
                        onClick={onRun}
                    >
                        Run now
                    </Button>
                </ReasonHint>
            </SettingsRow>
            {error && (
                <p
                    role="alert"
                    className="px-5 pb-4 type-small text-status-error"
                >
                    {error}
                </p>
            )}
            {renderOutcome(commandsHref)}
        </SettingsCard>
    );
}

function LiveOutcome({
    initial,
    commandsHref,
}: {
    initial: Run;
    commandsHref: string;
}) {
    const { run } = useRun(initial.id, initial);

    return <RunOutcome run={run ?? initial} commandsHref={commandsHref} />;
}

/** How the run is going: status word and icon, how it ended, where its output is. */
export function RunOutcome({
    run: current,
    commandsHref,
}: {
    run: Run;
    commandsHref: string;
}) {
    const status = runStatus[current.status];
    const took = shortRunDuration(current);
    const said = outcome(current);

    return (
        <div
            aria-live="polite"
            className="flex flex-wrap items-center gap-x-3 gap-y-1 border-t px-5 py-3 type-small text-muted-foreground"
        >
            <StatusPill
                state={status.state}
                label={status.label}
                detail={took ?? undefined}
            />
            {said && <span className="min-w-0">{said}</span>}
            <Link
                href={commandsHref}
                className="ml-auto text-foreground underline-offset-4 hover:underline"
            >
                Output in Commands
            </Link>
        </div>
    );
}
