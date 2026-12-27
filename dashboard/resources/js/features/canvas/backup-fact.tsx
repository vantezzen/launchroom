import { Link } from '@inertiajs/react';
import type { MouseEvent, ReactNode } from 'react';
import type { StatusState } from '@/components/status';
import { StatusIcon } from '@/components/status';
import { panelVisitOptions } from '@/features/service-panel/use-panel-navigation';
import { shortAge } from '@/lib/format';
import { cn } from '@/lib/utils';

type Health = App.Data.Backups.ServiceBackupStatusData;

const states: Record<App.Enums.Backups.BackupHealth, StatusState> = {
    ok: 'active',
    stale: 'warning',
    failing: 'failed',
    running: 'progress',
    none: 'idle',
    unconfigured: 'warning',
};

/**
 * The backup line of a database (or a service with a volume) where its
 * data is (U48, docs/14 §3 "Visibility"): when it was last backed up and,
 * once proven, that a test restore passed. Without backup storage it says
 * the data isn't protected and links where to add storage.
 */
export function backupFact(
    health: Health,
    restoreTestedAt: string | null,
    now: number = Date.now(),
): { state: StatusState; label: string; tested: string | null } {
    const last =
        health.lastSuccessfulAt === null
            ? null
            : shortAge(health.lastSuccessfulAt, now);
    const tested =
        restoreTestedAt === null
            ? null
            : `Restore tested ${shortAge(restoreTestedAt, now)}`;

    switch (health.status) {
        case 'ok':
            return {
                state: states.ok,
                label: `Backed up ${last}`,
                tested,
            };
        case 'stale':
            return {
                state: states.stale,
                label: `Last backup ${last}`,
                tested: null,
            };
        case 'failing':
            return {
                state: states.failing,
                label: 'Last backup failed',
                tested: null,
            };
        case 'running':
            return { state: states.running, label: 'Backing up', tested };
        case 'none':
            return {
                state: states.none,
                label: 'No backup yet',
                tested: null,
            };
        case 'unconfigured':
            return {
                state: states.unconfigured,
                label: 'Not protected yet',
                tested: null,
            };
    }
}

const linkClass =
    'nodrag nopan rounded-sm underline-offset-4 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

/**
 * `BackupFact` on canvas nodes and the service panel: the state, its word
 * linking to the service's Backups settings (`backupsHref`), and under it
 * "Restore tested 5d ago" or, without storage, "Add backup storage"
 * (`storageHref`, Settings → Backups).
 */
export function BackupFact({
    health,
    restoreTestedAt,
    backupsHref,
    storageHref,
    className,
}: {
    health: Health;
    restoreTestedAt: string | null;
    /** The service's Backups settings; opened as the panel on the canvas. */
    backupsHref?: string;
    /** Where backup storage is added (Settings → Backups). */
    storageHref?: string;
    className?: string;
}) {
    const fact = backupFact(health, restoreTestedAt);
    const stop = (event: MouseEvent) => event.stopPropagation();
    let word: ReactNode = fact.label;

    if (backupsHref && health.status !== 'unconfigured') {
        word = (
            <Link
                href={backupsHref}
                {...panelVisitOptions()}
                className={linkClass}
                onClick={stop}
            >
                {fact.label}
            </Link>
        );
    }

    return (
        <span
            className={cn(
                'flex min-w-0 flex-col gap-0.5 type-small text-muted-foreground',
                className,
            )}
        >
            <span className="flex min-w-0 items-center gap-1.5">
                <StatusIcon state={fact.state} className="size-3" />
                <span className="truncate">{word}</span>
            </span>
            {health.status === 'unconfigured' && storageHref && (
                <Link
                    href={storageHref}
                    className={cn(
                        linkClass,
                        'ml-[18px] self-start text-signal',
                    )}
                    onClick={stop}
                >
                    Add a backup destination
                </Link>
            )}
            {fact.tested && (
                <span
                    className="ml-[18px] truncate"
                    title={
                        restoreTestedAt
                            ? new Date(restoreTestedAt).toLocaleString()
                            : undefined
                    }
                >
                    {fact.tested}
                </span>
            )}
        </span>
    );
}
