import { Check, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type ScopeRow = {
    id: string;
    /** A verb phrase: "Read projects and services". */
    label: string;
    /** One plain line: "Names, builds, domains and schedules". */
    detail?: string;
    /**
     * `granted` once the token was checked and has it, `missing` when it
     * doesn't (the reason replaces the detail), `unchecked` before Connect (a muted check: what it would do).
     */
    state?: 'unchecked' | 'granted' | 'missing';
    /** Why it's missing, with the fix: "Create a token with read:sensitive." */
    reason?: string;
};

/**
 * "What launchroom can do with it" for a token step (docs/notes 04 §2):
 * a recessed box of read-only rows, each a verb phrase and one line, then
 * one sentence of what never happens. A scope the token lacks fails in
 * place, on its own row, with an amber ⚠ and the fix.
 */
export function ScopeRows({
    title = 'What launchroom can do with it',
    rows,
    footnote,
    className,
}: {
    title?: string;
    rows: ScopeRow[];
    /** The safety sentence: "launchroom only reads from Railway. Nothing there is changed or deleted." */
    footnote?: ReactNode;
    className?: string;
}) {
    return (
        <section
            aria-label={title}
            className={cn(
                'flex flex-col gap-3 rounded-xl bg-recessed px-4 py-3.5',
                className,
            )}
        >
            <h3 className="type-label">{title}</h3>
            <ul className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex min-w-0 items-start gap-2.5"
                    >
                        <ScopeIcon state={row.state ?? 'unchecked'} />
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="type-body font-medium">
                                {row.state === 'missing' && (
                                    <span className="sr-only">Missing: </span>
                                )}
                                {row.label}
                            </span>
                            {row.state === 'missing' && row.reason ? (
                                <span className="type-small text-status-progress">
                                    {row.reason}
                                </span>
                            ) : (
                                row.detail && (
                                    <span className="type-small text-muted-foreground">
                                        {row.detail}
                                    </span>
                                )
                            )}
                        </span>
                    </li>
                ))}
            </ul>
            {footnote && (
                <p className="border-t pt-3 type-small text-muted-foreground">
                    {footnote}
                </p>
            )}
        </section>
    );
}

function ScopeIcon({ state }: { state: NonNullable<ScopeRow['state']> }) {
    if (state === 'missing') {
        return (
            <TriangleAlert
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-status-progress"
            />
        );
    }

    if (state === 'granted') {
        return (
            <Check
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-status-ok"
            />
        );
    }

    return (
        <Check
            aria-hidden="true"
            className="mt-0.5 size-4 shrink-0 text-muted-foreground"
        />
    );
}
