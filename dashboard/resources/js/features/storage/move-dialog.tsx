import { Link, useForm } from '@inertiajs/react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes, listNames } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { storagePlan } from '@/routes/services';
import { store } from '@/routes/services/storage-move';
import { index as storageIndex } from '@/routes/storage';
import { about, aboutRange } from './format';
import { PlaceOption } from './target-option';

type Plan = App.Data.Storage.ServiceStoragePlanData;

/** "Move to another storage" of a service: loads its plan when opened. */
export function MoveStorageDialog({
    instanceId,
    service,
    target = null,
    only = null,
    open,
    onOpenChange,
}: {
    instanceId: string;
    service: string;
    /** The place picked at first, instead of the suggested one. */
    target?: string | null;
    /** The volumes picked at first; null is all of them. */
    only?: string[] | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [volumes, setVolumes] = useState<string[] | null>(only);
    const { data, isError, error, isPlaceholderData } = useQuery({
        queryKey: ['storage-plan', instanceId, volumes],
        queryFn: ({ signal }) =>
            requestJson<Plan>(
                'get',
                storagePlan(
                    instanceId,
                    volumes ? { query: { volumes } } : undefined,
                ).url,
                undefined,
                signal,
            ),
        // None picked: nothing to plan, the last numbers stay.
        enabled: open && volumes?.length !== 0,
        placeholderData: keepPreviousData,
        staleTime: 0,
        gcTime: 0,
        retry: false,
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] gap-6 overflow-y-auto sm:max-w-xl">
                <div className="flex flex-col gap-1.5">
                    <DialogTitle className="pr-6">
                        Move {service} to another storage
                    </DialogTitle>
                    <DialogDescription>
                        Its data is copied while it runs. It then stops for the
                        last changes and starts in the new place.
                    </DialogDescription>
                </div>
                {data ? (
                    <MoveStorageForm
                        plan={data}
                        target={target}
                        volumes={volumes}
                        onVolumes={setVolumes}
                        outdated={isPlaceholderData}
                        onDone={() => onOpenChange(false)}
                    />
                ) : isError ? (
                    <Callout tone="error" title="The storages couldn’t be read">
                        {error.message}
                    </Callout>
                ) : (
                    <div aria-busy="true" className="flex flex-col gap-3">
                        <Skeleton className="h-[74px] rounded-xl" />
                        <Skeleton className="h-[74px] rounded-xl" />
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** The dialog's body for a loaded plan (the design gallery shows it on its own). */
export function MoveStorageForm({
    plan,
    target: first = null,
    volumes = null,
    onVolumes,
    outdated = false,
    onDone,
    dialog = true,
}: {
    plan: Plan;
    /** The place picked at first, where it can go. */
    target?: string | null;
    /** The picked ones of `plan.data`; null is all of it. */
    volumes?: string[] | null;
    onVolumes?: (volumes: string[] | null) => void;
    /** The plan for the current choice is on its way. */
    outdated?: boolean;
    onDone: () => void;
    /** False outside a dialog (the design gallery): Cancel has nothing to close. */
    dialog?: boolean;
}) {
    const group = useId();
    const options = plan.targets.filter((target) => !target.current);
    const suggested = options.find(
        (target) => target.suggested && target.refusal === null,
    );
    const [chosen, setChosen] = useState<string | null>(
        () =>
            (
                options.find(
                    (target) =>
                        target.place.key === first && target.refusal === null,
                ) ??
                suggested ??
                options.find((target) => target.refusal === null)
            )?.place.key ?? null,
    );
    const form = useForm({ storage: '', confirmed: false });
    const target = options.find((option) => option.place.key === chosen);
    const moving = plan.data.filter(
        (item) => volumes === null || volumes.includes(item.id),
    );
    const bytes = moving.reduce((sum, item) => sum + (item.bytes ?? 0), 0);
    const measured = moving.every((item) => item.bytes !== null);
    const from = [
        ...new Set(
            moving
                .filter((item) => item.key !== target?.place.key)
                .map((item) => item.place),
        ),
    ];
    const [error] = Object.values(form.errors);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (!target) {
            return;
        }

        form.transform(({ confirmed }) => ({
            storage: target.place.key,
            volumes,
            confirmed,
        }));
        form.post(store(plan.instanceId).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
        });
    };

    return (
        <form onSubmit={submit} className="flex min-w-0 flex-col gap-6">
            {plan.blocked && (
                <Callout tone="warning" title="Not possible right now">
                    {plan.blocked}
                </Callout>
            )}
            {plan.data.length > 1 && options.length > 0 && (
                <VolumeChoice
                    data={plan.data}
                    picked={moving.map((item) => item.id)}
                    disabled={plan.blocked !== null}
                    onChange={(picked) => {
                        form.setData('confirmed', false);
                        form.clearErrors();
                        onVolumes?.(
                            picked.length === plan.data.length ? null : picked,
                        );
                    }}
                />
            )}
            {options.length === 0 ? (
                !plan.blocked && (
                    <Callout
                        title={`${plan.server ?? 'The server'} has no other storage`}
                        actions={
                            plan.canAddStorage && (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={storageIndex()}>
                                        Add storage
                                    </Link>
                                </Button>
                            )
                        }
                    >
                        Connect a disk or network storage to it first.
                    </Callout>
                )
            ) : (
                <fieldset
                    disabled={plan.blocked !== null}
                    className="flex min-w-0 flex-col gap-2.5"
                >
                    <legend className="mb-2.5 type-label">
                        {measured && bytes > 0
                            ? `Move its ${formatBytes(bytes)} to`
                            : 'Move its data to'}
                    </legend>
                    {options.map((option) => (
                        <PlaceOption
                            key={option.place.key}
                            group={group}
                            value={option.place.key}
                            checked={option.place.key === chosen}
                            onSelect={() => {
                                setChosen(option.place.key);
                                form.setData('confirmed', false);
                                form.clearErrors();
                            }}
                            type={option.place.type}
                            server={plan.device?.kind}
                            title={option.place.name}
                            badge={option.recommended ? 'Recommended' : null}
                            detail={
                                option.place.freeAfterBytes === null
                                    ? 'Free space not measured yet'
                                    : `${formatBytes(option.place.freeAfterBytes)} free after the move`
                            }
                            speed={option.place.speed}
                            refusal={option.refusal}
                        />
                    ))}
                </fieldset>
            )}

            {target && !plan.blocked && moving.length > 0 && (
                <>
                    <dl className="grid grid-cols-2 overflow-hidden rounded-xl border bg-recessed">
                        <Fact
                            label="Copying"
                            value={
                                plan.copySeconds === null
                                    ? 'Depends on its size'
                                    : about(plan.copySeconds)
                            }
                            detail={`${plan.service} keeps running`}
                        />
                        <Fact
                            label="Down for"
                            value={downtime(plan)}
                            detail={
                                plan.kind === 'database'
                                    ? 'Depends on how much it writes'
                                    : 'While the last changes are copied'
                            }
                        />
                        <p className="col-span-2 border-t px-4 py-3 type-small text-muted-foreground">
                            If it would be down for more than{' '}
                            {about(plan.asksAfterSeconds)}, launchroom asks you
                            before it stops.
                            {plan.heldServices.length > 0 &&
                                ` ${listNames(plan.heldServices)} can’t reach it while it is down.`}
                        </p>
                    </dl>
                    <p className="type-small text-muted-foreground">
                        The old copy stays on {listNames(from)} until you delete
                        it.
                    </p>
                    <div className="grid">
                        {options.map((option) => (
                            <Warnings
                                key={option.place.key}
                                target={option}
                                shown={option === target}
                                confirmed={form.data.confirmed}
                                onConfirm={(confirmed) =>
                                    form.setData('confirmed', confirmed)
                                }
                            />
                        ))}
                    </div>
                </>
            )}
            <InputError message={error} />
            <DialogFooter className="gap-2">
                {dialog && (
                    <DialogClose asChild>
                        <Button type="button" variant="ghost">
                            Cancel
                        </Button>
                    </DialogClose>
                )}
                <Button
                    type="submit"
                    disabled={
                        !target ||
                        plan.blocked !== null ||
                        moving.length === 0 ||
                        outdated ||
                        target.refusal !== null ||
                        form.processing ||
                        (target.needsConfirmation && !form.data.confirmed)
                    }
                >
                    {form.processing && <Spinner />}
                    {target ? `Move to ${target.place.name}` : 'Move'}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * What to know before moving to one place. All of them lie on top of each
 * other, so the button stays where it is when another place is picked.
 */
function Warnings({
    target,
    shown,
    confirmed,
    onConfirm,
}: {
    target: Plan['targets'][number];
    shown: boolean;
    confirmed: boolean;
    onConfirm: (confirmed: boolean) => void;
}) {
    if (target.warnings.length === 0 || target.refusal !== null) {
        return null;
    }

    return (
        <div
            inert={!shown}
            className={cn('col-start-1 row-start-1', !shown && 'invisible')}
        >
            <Callout
                tone="warning"
                title={`Before you move it to ${target.place.name}`}
            >
                {target.warnings.map((warning) => (
                    <p key={warning}>{warning}</p>
                ))}
                {target.needsConfirmation && (
                    <label className="flex items-center gap-2.5 pt-1 type-body text-foreground">
                        <Checkbox
                            checked={shown && confirmed}
                            onCheckedChange={(checked) =>
                                onConfirm(checked === true)
                            }
                        />
                        Move it anyway
                    </label>
                )}
            </Callout>
        </div>
    );
}

/** From writing little to copying everything again; one number when both read the same. */
function downtime(plan: Plan): string {
    if (plan.downtimeSeconds === null) {
        return 'Not known yet';
    }

    return aboutRange(
        plan.downtimeSeconds,
        plan.longestDowntimeSeconds ?? plan.downtimeSeconds,
    );
}

/** Which of the service's data moves, when it keeps data in more than one place. */
function VolumeChoice({
    data,
    picked,
    disabled,
    onChange,
}: {
    data: Plan['data'];
    picked: string[];
    disabled: boolean;
    onChange: (picked: string[]) => void;
}) {
    return (
        <fieldset disabled={disabled} className="flex min-w-0 flex-col">
            <legend className="mb-2.5 type-label">What to move</legend>
            <div className="divide-y rounded-xl border bg-card">
                {data.map((item) => (
                    <label
                        key={item.id}
                        className="flex min-w-0 cursor-pointer items-center gap-3 px-4 py-3"
                    >
                        <Checkbox
                            checked={picked.includes(item.id)}
                            onCheckedChange={(checked) =>
                                onChange(
                                    data
                                        .map((other) => other.id)
                                        .filter((id) =>
                                            id === item.id
                                                ? checked === true
                                                : picked.includes(id),
                                        ),
                                )
                            }
                        />
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className="truncate type-mono-small text-foreground">
                                {item.mountPath}
                            </span>
                            <span className="truncate type-small text-muted-foreground">
                                {item.place}
                            </span>
                        </span>
                        {item.bytes !== null && (
                            <span className="type-small text-muted-foreground tabular-nums">
                                {formatBytes(item.bytes)}
                            </span>
                        )}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function Fact({
    label,
    value,
    detail,
}: {
    label: string;
    value: string;
    detail: string;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-0.5 px-4 py-3.5 [&+div]:border-l">
            <dt className="type-small text-muted-foreground">{label}</dt>
            <dd className="type-heading">{value}</dd>
            <dd className="type-small text-muted-foreground">{detail}</dd>
        </div>
    );
}
