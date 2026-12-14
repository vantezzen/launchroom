import { router } from '@inertiajs/react';
import { Gauge } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { openStagedChanges } from '@/features/staged-changes/staged-changes-sheet';
import { cn } from '@/lib/utils';
import { dismiss, stage } from '@/routes/projects/services/replica-hint';

type Hint = App.Data.Scaling.ReplicaHintData;

/**
 * The CPU-bound insight (D153, docs/15 §2.5): "web could use another
 * replica" with the numbers behind it. **Add a replica** stages one more
 * replica and opens Review & apply; **Dismiss** hides it for 30 days.
 * Calm on purpose: a muted row with a gauge, no colour, no alert.
 */
export function ReplicaHint({
    hint,
    project,
    environment,
    framed = false,
}: {
    hint: Hint;
    project: string;
    environment: string;
    /** Analytics → Resources draws it as a card; the panel as a row. */
    framed?: boolean;
}) {
    const [busy, setBusy] = useState<'stage' | 'dismiss' | null>(null);
    const route = { project, environment, service: hint.serviceId };

    const post = (action: 'stage' | 'dismiss') => {
        setBusy(action);
        router.post(
            (action === 'stage' ? stage(route) : dismiss(route)).url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    if (action === 'stage') {
                        openStagedChanges();
                    }
                },
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <div
            role="note"
            aria-label={hint.title}
            className={cn(
                'flex flex-wrap items-center gap-x-3 gap-y-2 type-small text-muted-foreground',
                framed
                    ? 'rounded-[14px] border bg-card px-5 py-4'
                    : 'rounded-lg bg-muted px-3 py-2',
            )}
        >
            <Gauge
                aria-hidden="true"
                className="size-3.5 shrink-0 self-start text-foreground sm:mt-0.5"
            />
            <div className="flex min-w-0 flex-1 basis-56 flex-col gap-0.5">
                <p className="text-foreground">{hint.title}</p>
                <p>{hint.detail}</p>
            </div>
            {hint.canAct && (
                <div className="flex items-center gap-1">
                    <Button
                        size="sm"
                        variant="outline"
                        className="h-7"
                        disabled={busy !== null}
                        onClick={() => post('stage')}
                    >
                        Add a replica
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        className="h-7"
                        disabled={busy !== null}
                        onClick={() => post('dismiss')}
                    >
                        Dismiss
                    </Button>
                </div>
            )}
        </div>
    );
}
