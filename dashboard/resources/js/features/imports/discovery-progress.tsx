import { Check, Clock } from 'lucide-react';
import { ProgressRing } from '@/components/progress-ring';
import { Progress } from '@/components/ui/progress';
import { cn } from '@/lib/utils';
import { labelOf, vocabulary } from '@/lib/vocabulary';
import { SourceLogo } from './source-picker';
import { sourceLabel, sourcePhases } from './sources';
import type { SourceKind } from './sources';

type Phase = App.Enums.Imports.DiscoveryPhase;

/** "14:20" in the viewer's time. */
export function clockTime(iso: string): string {
    return new Date(iso).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

/**
 * Reading the source (docs/notes 04 §3): the platform's logo, what it reads
 * now with a count, and the phases as a quiet row of steps. A rate limit is
 * a calm wait with the time it continues, never an error; the page can be
 * closed either way because discovery runs on the dashboard's server.
 */
export function DiscoveryProgress({
    source,
    phase,
    done,
    total,
    resumeAt = null,
    className,
}: {
    source: SourceKind;
    phase: Phase | null;
    done: number;
    total: number | null;
    /** Set while the source's rate limit holds discovery back. */
    resumeAt?: string | null;
    className?: string;
}) {
    const label = sourceLabel(source);
    const phases = sourcePhases(source);
    const current = phase ? phases.indexOf(phase) : 0;
    const waiting = resumeAt !== null;
    const word =
        (phase && labelOf(vocabulary.Imports.DiscoveryPhase, phase)) ??
        'Reading';

    return (
        <div
            className={cn(
                'flex flex-col gap-6 rounded-xl bg-recessed px-5 py-6 sm:px-6',
                className,
            )}
        >
            <div className="flex items-start gap-4">
                <SourceLogo kind={source} size={44} className="shadow-card" />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <p
                        role="status"
                        aria-live="polite"
                        className="flex items-center gap-2 type-label"
                    >
                        {waiting ? (
                            <>
                                <Clock
                                    aria-hidden="true"
                                    className="size-4 text-status-progress"
                                />
                                Waiting for {label}'s rate limit, continues at{' '}
                                {clockTime(resumeAt)}
                            </>
                        ) : (
                            <>
                                <ProgressRing className="size-4" />
                                {word} from {label}
                                {total !== null && total > 0 && (
                                    <span className="font-normal text-muted-foreground tabular-nums">
                                        {done} of {total}
                                    </span>
                                )}
                            </>
                        )}
                    </p>
                    <p className="type-small text-muted-foreground">
                        {waiting
                            ? `${label} limits how often its API answers. Reading continues automatically, and you can close this page.`
                            : 'Usually under a minute. You can close this page, reading continues on your server.'}
                    </p>
                </div>
            </div>

            {total !== null && total > 0 && !waiting && (
                <Progress
                    value={(done / total) * 100}
                    aria-label={`${word}: ${done} of ${total}`}
                />
            )}

            <ol
                aria-label="What gets read"
                className="flex flex-wrap gap-x-5 gap-y-2"
            >
                {phases.map((entry, index) => {
                    const state =
                        index < current
                            ? 'done'
                            : index === current
                              ? 'now'
                              : 'next';

                    return (
                        <li
                            key={entry}
                            className={cn(
                                'flex items-center gap-1.5 type-small',
                                state === 'next'
                                    ? 'text-faint'
                                    : state === 'now'
                                      ? 'text-foreground'
                                      : 'text-muted-foreground',
                            )}
                        >
                            {state === 'done' ? (
                                <Check
                                    aria-hidden="true"
                                    className="size-3.5 text-status-ok"
                                />
                            ) : (
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'size-1.5 rounded-full',
                                        state === 'now'
                                            ? 'bg-status-progress'
                                            : 'bg-border-strong',
                                    )}
                                />
                            )}
                            {phaseNoun(entry)}
                            <span className="sr-only">
                                {state === 'done'
                                    ? ' (read)'
                                    : state === 'now'
                                      ? ' (reading now)'
                                      : ''}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </div>
    );
}

/** "Projects", "Variables": the phase as a noun for the row of steps. */
function phaseNoun(phase: Phase): string {
    return phase.charAt(0).toUpperCase() + phase.slice(1);
}
