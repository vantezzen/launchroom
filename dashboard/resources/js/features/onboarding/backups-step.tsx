import { Link } from '@inertiajs/react';
import { Check, CircleArrowUp } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { AutoUpdateRow } from '@/features/updates/update-preferences';
import { cn } from '@/lib/utils';
import { index as backupSettings } from '@/routes/backups';

type Onboarding = App.Data.Instance.OnboardingData;

/** The backup is complete: storage, and for the instance owner the recovery kit. */
export function backupsReady(data: Onboarding): boolean {
    return (
        data.teamBackupsConfigured &&
        (data.scope === 'team' || !data.recoveryKit.needsAttention)
    );
}

/** The row's line: where backups go and how updates install. */
export function backupsLine(
    data: Onboarding,
    status: App.Enums.Instance.OnboardingStepStatus,
): string {
    const target = data.backupDestinationName ?? 'your storage';
    const { updates } = data;

    if (status === 'done') {
        return updates === null
            ? `Backups go to ${target}.`
            : updates.autoUpdate
              ? `Backups go to ${target}, updates install at night.`
              : `Backups go to ${target}, updates wait for you.`;
    }

    if (status === 'skipped') {
        return data.teamBackupsConfigured
            ? `Backups go to ${target}. The rest isn’t set up yet.`
            : 'Your data has no copy off your servers yet.';
    }

    if (updates === null) {
        return 'A daily copy of your data in S3-compatible storage you own.';
    }

    return backupsReady(data)
        ? `Backups go to ${target}. Updates can install automatically now.`
        : 'A daily copy in S3-compatible storage you own, then automatic updates.';
}

/**
 * Get started's backups step: the parts of the one setup on the Backups
 * page and, for the instance owner, automatic updates, which need that
 * backup (D181).
 */
export function BackupsStep({
    data,
    onContinue,
}: {
    data: Onboarding;
    onContinue: () => void;
}) {
    const kit = data.recoveryKit;
    const ready = backupsReady(data);
    const items: [boolean, string][] =
        data.scope === 'instance'
            ? [
                  [
                      data.teamBackupsConfigured && kit.destinationConfigured,
                      'Destination',
                  ],
                  [kit.passphraseSet, 'Recovery passphrase'],
                  [kit.kitConfirmedAt !== null, 'Recovery kit'],
              ]
            : [];

    return (
        <>
            {items.length > 0 && (
                <ul className="flex flex-wrap gap-x-6 gap-y-2">
                    {items.map(([done, label]) => (
                        <li
                            key={label}
                            className="flex items-center gap-2 type-body"
                        >
                            {done ? (
                                <Check
                                    aria-hidden="true"
                                    className="size-4 text-status-ok"
                                />
                            ) : (
                                <span
                                    aria-hidden="true"
                                    className="size-4 rounded-full border border-dashed border-border-strong"
                                />
                            )}
                            <span
                                className={cn(!done && 'text-muted-foreground')}
                            >
                                {label}
                            </span>
                            <span className="sr-only">
                                {done ? 'done' : 'not done'}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!ready &&
                (data.canManageBackups ? (
                    <div>
                        <Button asChild>
                            <Link href={`${backupSettings().url}#setup`}>
                                {data.teamBackupsConfigured
                                    ? 'Finish setup'
                                    : 'Add destination'}
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <p className="type-body text-muted-foreground">
                        An owner or admin of this team can add a backup
                        destination.
                    </p>
                ))}
            {data.updates && (
                <div className="rounded-lg border">
                    <AutoUpdateRow
                        preferences={data.updates}
                        media={
                            <span
                                aria-hidden="true"
                                className="flex size-8 items-center justify-center rounded-md border bg-card text-muted-foreground"
                            >
                                <CircleArrowUp className="size-4" />
                            </span>
                        }
                    />
                </div>
            )}
            {ready && data.updates && (
                <div>
                    <Button onClick={onContinue}>
                        {data.updates.autoUpdate
                            ? 'Continue'
                            : 'Continue with manual updates'}
                    </Button>
                </div>
            )}
        </>
    );
}
