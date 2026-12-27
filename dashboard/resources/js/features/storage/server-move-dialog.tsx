import { useForm } from '@inertiajs/react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { ServiceGlyph } from '@/components/service-glyph';
import { TimeAgo } from '@/components/time-ago';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import {
    serverMove as serviceMove,
    serverPlan as servicePlan,
} from '@/routes/services';
import {
    serverMove as storageMove,
    serverPlan as storagePlan,
} from '@/routes/storage';
import { PlaceOption } from './target-option';

type Plan = App.Data.Moves.HandoverPlanData;

/** What moves: a disk with everything on it, or one service on shared storage. */
export type Moving = { kind: 'disk' | 'service'; id: string; name: string };

/**
 * "Move to another server" for data that isn't copied (docs/14 §13.8).
 * `target` fixes the server: the one that already found the disk.
 */
export function ServerMoveDialog({
    moving,
    target: fixed = null,
    open,
    onOpenChange,
}: {
    moving: Moving;
    target?: { id: string; name: string } | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] gap-6 overflow-y-auto sm:max-w-xl">
                <ServerMoveBody
                    moving={moving}
                    target={fixed}
                    onDone={() => onOpenChange(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

/** What the dialog holds; "Add storage" shows it for a disk it found. */
export function ServerMoveBody({
    moving,
    target: fixed = null,
    onDone,
}: {
    moving: Moving;
    target?: { id: string; name: string } | null;
    onDone: () => void;
}) {
    const disk = moving.kind === 'disk';

    return (
        <>
            <div className="flex flex-col gap-1.5">
                <DialogTitle className="pr-6">
                    {fixed
                        ? `Use ${moving.name} on ${fixed.name}`
                        : `Move ${moving.name} to another server`}
                </DialogTitle>
                <DialogDescription>
                    {disk
                        ? fixed
                            ? 'Everything on this disk moves with it. Nothing is copied.'
                            : 'Everything on this disk moves together. Its services are down until you have attached the disk to the other server.'
                        : 'Both servers use the same storage, so nothing is copied. The service stops on one and starts on the other.'}
                </DialogDescription>
            </div>
            <LoadedForm moving={moving} fixed={fixed} onDone={onDone} />
        </>
    );
}

function LoadedForm({
    moving,
    fixed,
    onDone,
}: {
    moving: Moving;
    fixed: { id: string; name: string } | null;
    onDone: () => void;
}) {
    const [target, setTarget] = useState<string | null>(fixed?.id ?? null);
    const options = target ? { query: { target } } : undefined;
    const { data, isError, error, isPlaceholderData } = useQuery({
        queryKey: ['server-plan', moving.kind, moving.id, target],
        queryFn: ({ signal }) =>
            requestJson<Plan>(
                'get',
                (moving.kind === 'disk'
                    ? storagePlan(moving.id, options)
                    : servicePlan(moving.id, options)
                ).url,
                undefined,
                signal,
            ),
        placeholderData: keepPreviousData,
        staleTime: 0,
        gcTime: 0,
        retry: false,
    });

    if (data) {
        return (
            <ServerMoveForm
                moving={moving}
                plan={data}
                fixed={fixed !== null}
                target={target}
                onTarget={setTarget}
                outdated={isPlaceholderData}
                onDone={onDone}
            />
        );
    }

    return isError ? (
        <Callout tone="error" title="The servers couldn’t be read">
            {error.message}
        </Callout>
    ) : (
        <div aria-busy="true" className="flex flex-col gap-3">
            <Skeleton className="h-[74px] rounded-xl" />
            <Skeleton className="h-[74px] rounded-xl" />
        </div>
    );
}

/** The dialog's body for a loaded plan (the design gallery shows it on its own). */
export function ServerMoveForm({
    moving,
    plan,
    fixed = false,
    target,
    onTarget,
    outdated = false,
    onDone,
    dialog = true,
}: {
    moving: Moving;
    plan: Plan;
    fixed?: boolean;
    target: string | null;
    onTarget: (target: string) => void;
    /** The plan for the picked server is on its way. */
    outdated?: boolean;
    onDone: () => void;
    /** False outside a dialog: Cancel has nothing to close. */
    dialog?: boolean;
}) {
    const group = useId();
    const disk = moving.kind === 'disk';
    const [backupFirst, setBackupFirst] = useState(true);
    const form = useForm({
        target: '',
        confirmation: '',
        backupFirst: false,
        sourceOff: false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const picked = plan.targets.find((option) => option.id === target);
    const ready =
        target !== null &&
        !outdated &&
        plan.blockers.length === 0 &&
        (!disk || form.data.confirmation.trim() === moving.name) &&
        (!plan.asksOff || form.data.sourceOff);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            target: target ?? '',
            confirmation: disk ? data.confirmation.trim() : null,
            backupFirst: plan.canBackUpFirst && backupFirst,
        }));
        form.post(
            (disk ? storageMove(moving.id) : serviceMove(moving.id)).url,
            { preserveScroll: true, preserveState: true, onSuccess: onDone },
        );
    };

    return (
        <form onSubmit={submit} className="flex min-w-0 flex-col gap-6">
            {!fixed &&
                (plan.targets.length === 0 ? (
                    <Callout tone="info" title="No other server">
                        {disk
                            ? 'Add another server first.'
                            : `Connect ${plan.storage} to another server first.`}
                    </Callout>
                ) : (
                    <fieldset className="flex min-w-0 flex-col gap-2.5">
                        <legend className="sr-only">Server</legend>
                        {plan.targets.map((option) => (
                            <PlaceOption
                                key={option.id}
                                group={group}
                                value={option.id}
                                checked={option.id === target}
                                onSelect={() => onTarget(option.id)}
                                type="own"
                                server={option.device.kind}
                                title={option.name}
                                detail="Online"
                                refusal={option.reason}
                            />
                        ))}
                    </fieldset>
                ))}

            {target !== null && plan.blockers.length > 0 && !outdated && (
                <Callout
                    tone="warning"
                    title={`It can’t move to ${picked?.name ?? 'this server'} yet`}
                >
                    <ul className="flex flex-col gap-1">
                        {plan.blockers.map((blocker) => (
                            <li key={blocker}>{blocker}</li>
                        ))}
                    </ul>
                </Callout>
            )}

            {plan.services.length > 0 && (
                <ul
                    aria-label="Services that move"
                    className={cn(
                        'max-h-64 divide-y overflow-y-auto rounded-xl border bg-card transition-opacity duration-fast',
                        outdated && 'opacity-60',
                    )}
                >
                    {plan.services.map((service) => (
                        <li
                            key={service.id}
                            className="flex min-w-0 items-center gap-3 px-4 py-2.5"
                        >
                            <ServiceGlyph logo={service.logo} />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate type-body font-medium">
                                    {service.name}
                                </span>
                                <span className="truncate type-small text-muted-foreground">
                                    {service.scope}
                                    {plan.asksOff &&
                                        service.note &&
                                        `, ${service.note}`}
                                </span>
                            </span>
                            <span className="shrink-0 text-right type-small text-muted-foreground">
                                {!plan.asksOff ? (
                                    service.note
                                ) : service.lastBackupAt ? (
                                    <>
                                        Backed up{' '}
                                        <TimeAgo value={service.lastBackupAt} />
                                    </>
                                ) : (
                                    'No backup'
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {plan.canBackUpFirst && (
                <label className="flex cursor-pointer items-center gap-2.5 type-body">
                    <Checkbox
                        checked={backupFirst}
                        onCheckedChange={(checked) =>
                            setBackupFirst(checked === true)
                        }
                    />
                    Back up first, while everything still runs
                </label>
            )}

            {plan.asksOff && (
                <Callout
                    tone="error"
                    title={`Make sure that ${plan.from} is off`}
                >
                    {plan.offWarning}
                    <label className="mt-3 flex cursor-pointer items-start gap-2.5 text-foreground">
                        <Checkbox
                            className="mt-0.5"
                            checked={form.data.sourceOff}
                            onCheckedChange={(checked) =>
                                form.setData('sourceOff', checked === true)
                            }
                        />
                        {disk
                            ? `The disk is detached from ${plan.from}, or ${plan.from} is turned off`
                            : `${plan.from} is turned off`}
                    </label>
                    <InputError message={errors.sourceOff} />
                </Callout>
            )}

            {disk && (
                <div className="grid gap-2">
                    <Label htmlFor={`${group}-name`}>
                        Type{' '}
                        <span className="type-mono-small">{moving.name}</span>{' '}
                        to confirm
                    </Label>
                    <Input
                        id={`${group}-name`}
                        value={form.data.confirmation}
                        autoComplete="off"
                        spellCheck={false}
                        onChange={(event) =>
                            form.setData('confirmation', event.target.value)
                        }
                    />
                    <InputError message={errors.confirmation} />
                </div>
            )}
            <InputError message={errors.target} />

            <DialogFooter className="gap-2">
                {dialog ? (
                    <DialogClose asChild>
                        <Button type="button" variant="ghost">
                            Cancel
                        </Button>
                    </DialogClose>
                ) : (
                    <Button type="button" variant="ghost">
                        Cancel
                    </Button>
                )}
                <Button type="submit" disabled={!ready || form.processing}>
                    {form.processing && <Spinner />}
                    {fixed
                        ? 'Take over'
                        : disk && !plan.asksOff
                          ? 'Stop and move'
                          : 'Move'}
                </Button>
            </DialogFooter>
        </form>
    );
}
