import { ArrowUpCircle, Check, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import InputError from '@/components/input-error';
import { OptionCards } from '@/components/patterns/option-cards';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { RequestFailed, requestJson } from '@/lib/http';
import { formatBytes, formatEstimate, listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { store as startRoute } from '@/routes/transfers/services/upgrade';

export type DatabaseUpgrade = App.Data.Databases.DatabaseUpgradeData;

/**
 * The review before a major version upgrade (D148, docs/14 §15): which
 * version, how big and how long the apps stop, what happens step by step
 * and how to go back, then the service's name typed to confirm.
 */
export function UpgradeSheet({
    open,
    onOpenChange,
    data,
    serviceInstanceId,
    onStarted,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    data: DatabaseUpgrade;
    serviceInstanceId: string;
    onStarted: (next: DatabaseUpgrade) => void;
}) {
    const newest = data.targets[data.targets.length - 1] ?? null;
    const [version, setVersion] = useState<string | null>(newest);
    const [typed, setTyped] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (open) {
            setVersion(data.targets[data.targets.length - 1] ?? null);
            setTyped('');
            setError(null);
        }
    }, [open, data.targets]);

    const target = version === null ? '' : `${data.engine} ${version}`;
    const current = `${data.engine} ${data.current}`;
    const stops = data.dependents;
    const ready = version !== null && typed.trim() === data.slug && !busy;

    const steps: { text: string; warn?: boolean }[] = [
        data.backupDestination
            ? { text: `A safety backup of ${data.serviceName} first` }
            : {
                  text: 'There is no backup destination, so no safety backup is taken. You can still roll back to the old database.',
                  warn: true,
              },
        {
            text: `${target} starts next to ${current} on its own volume`,
        },
        stops.length > 0
            ? {
                  text: `${listNames(stops)} stop${stops.length === 1 ? 's' : ''}${data.estimateSeconds !== null ? `, ${formatEstimate(data.estimateSeconds)}` : ''}. ${stops.length === 1 ? 'Its address shows' : 'Their addresses show'} a maintenance page meanwhile`,
              }
            : { text: `Nothing else uses ${data.serviceName}` },
        {
            text: 'launchroom copies every database and checks that each table has the same number of rows',
        },
        {
            text: `${data.serviceName} switches to ${target}${stops.length > 0 ? ' and the apps start again' : ''}`,
        },
        {
            text: `${current} and its volume stay for ${data.retentionDays} days, so you can roll back in one step. Data written after the switch stays with ${target}`,
        },
    ];

    const submit = async () => {
        if (version === null) {
            return;
        }

        setBusy(true);
        setError(null);

        try {
            const next = await requestJson<DatabaseUpgrade>(
                'post',
                startRoute(serviceInstanceId).url,
                { version, confirmation: typed.trim() },
            );
            onStarted(next);
            onOpenChange(false);
            toast.success(`Upgrading ${data.serviceName} to ${target}`);
        } catch (failure) {
            setError(
                failure instanceof RequestFailed || failure instanceof Error
                    ? failure.message
                    : 'The upgrade couldn’t start.',
            );
        } finally {
            setBusy(false);
        }
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            size="lg"
            media={<ArrowUpCircle aria-hidden="true" className="size-5" />}
            title={`Upgrade ${data.serviceName}`}
            description={`From ${current} in ${data.environmentName}.`}
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button disabled={!ready} onClick={() => void submit()}>
                        {busy && <Spinner />}
                        {version === null ? 'Upgrade' : `Upgrade to ${target}`}
                    </Button>
                </div>
            }
        >
            {data.targets.length > 1 && (
                <SheetSection title="Version">
                    <OptionCards
                        label="Version to upgrade to"
                        value={version}
                        onChange={setVersion}
                        options={data.targets.map((each) => ({
                            value: each,
                            title: `${data.engine} ${each}`,
                            description:
                                each === newest
                                    ? 'The newest version launchroom offers.'
                                    : 'The next major version.',
                        }))}
                    />
                </SheetSection>
            )}

            <SheetSection title="Facts">
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-6 gap-y-2 rounded-lg border bg-recessed px-4 py-3">
                    <dt className="type-small text-muted-foreground">
                        Versions
                    </dt>
                    <dd className="type-mono-small">
                        {data.current} to {version ?? '?'}
                        {data.flavour !== null && ` with ${data.flavour}`}
                    </dd>
                    <dt className="type-small text-muted-foreground">Size</dt>
                    <dd className="type-mono-small">
                        {data.sizeBytes !== null
                            ? formatBytes(data.sizeBytes)
                            : 'Known once a backup ran'}
                    </dd>
                    <dt className="type-small text-muted-foreground">Stops</dt>
                    <dd className="type-mono-small">
                        {stops.length === 0
                            ? 'Nothing else uses it'
                            : `${listNames(stops)}, ${data.estimateSeconds !== null ? formatEstimate(data.estimateSeconds) : 'while the data is copied'}`}
                    </dd>
                    <dt className="type-small text-muted-foreground">
                        Rollback
                    </dt>
                    <dd className="type-mono-small">
                        {data.current} kept {data.retentionDays} days
                    </dd>
                </dl>
            </SheetSection>

            <SheetSection title="Steps">
                <ol className="flex flex-col gap-1.5">
                    {steps.map((step) => (
                        <li
                            key={step.text}
                            className={cn(
                                'flex items-start gap-2 type-body',
                                step.warn
                                    ? 'text-status-progress'
                                    : 'text-foreground',
                            )}
                        >
                            {step.warn ? (
                                <TriangleAlert
                                    aria-hidden="true"
                                    className="mt-0.5 size-4 shrink-0"
                                />
                            ) : (
                                <Check
                                    aria-hidden="true"
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                />
                            )}
                            <span>{step.text}</span>
                        </li>
                    ))}
                </ol>
                {data.flavour !== null && (
                    <p className="type-small text-muted-foreground">
                        {data.flavour} comes along: the new image has it built
                        in. Extensions are created again from the copy.
                    </p>
                )}
            </SheetSection>

            <SheetSection title="Confirm">
                <div className="flex flex-col gap-2">
                    <Label htmlFor="upgrade-confirmation">
                        Type <span className="type-mono">{data.slug}</span> to
                        confirm
                    </Label>
                    <Input
                        id="upgrade-confirmation"
                        className="font-mono"
                        autoComplete="off"
                        spellCheck={false}
                        value={typed}
                        onChange={(event) => setTyped(event.target.value)}
                    />
                    <InputError message={error ?? undefined} />
                </div>
            </SheetSection>
        </SidePanel>
    );
}
