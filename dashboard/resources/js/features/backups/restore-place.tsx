import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { useId, useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Skeleton } from '@/components/ui/skeleton';
import { SetUpDisk } from '@/features/storage/storage-step';
import { PlaceOption } from '@/features/storage/target-option';
import { formatBytes } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { restorePlan } from '@/routes/backups/services';

type Plan = App.Data.Backups.RestorePlanData;

const OWN = 'own';

/** What the restore dialog asks its plan for. */
export type RestoreQuestion = {
    mode: App.Enums.Backups.RestoreMode;
    snapshot?: string;
    pointInTime?: boolean;
    at?: string;
};

/**
 * Where a restore puts the data (D170): the plan for the picked backup and
 * mode, and the choice so far. `ready` is false while it can't start.
 */
export function useRestorePlace(
    instanceId: string,
    question: RestoreQuestion | null,
) {
    const [picked, setPicked] = useState<{
        mode: App.Enums.Backups.RestoreMode;
        place: string;
    } | null>(null);
    const [agreed, setAgreed] = useState<string | null>(null);
    const client = useQueryClient();
    const query = useQuery({
        queryKey: ['restore-plan', instanceId, question],
        queryFn: ({ signal }) =>
            requestJson<Plan>(
                'get',
                restorePlan(instanceId, {
                    query: {
                        ...question,
                        pointInTime: question?.pointInTime ? 1 : 0,
                    },
                }).url,
                undefined,
                signal,
            ),
        enabled: question !== null,
        staleTime: 0,
        gcTime: 0,
        retry: false,
    });
    const plan = query.data ?? null;
    const asNew = question?.mode === 'new_service';
    const place =
        plan === null || plan.places.length === 0
            ? null
            : picked !== null && picked.mode === question?.mode
              ? picked.place
              : (plan.suggested ?? (plan.anyServer ? OWN : null));
    const choice = plan?.places.find((item) => item.id === place);
    const refusal = choice ? choice.target.refusal : (plan?.refusal ?? null);
    const warnings = choice ? choice.target.warnings : (plan?.warnings ?? []);
    const needsConfirmation = choice
        ? choice.target.needsConfirmation
        : (plan?.needsConfirmation ?? false);
    const confirmed = agreed !== null && agreed === `${place}`;

    return {
        plan,
        error: query.error,
        place,
        // Where the data already is, a slow disk is no news.
        warnings: needsConfirmation || place !== plan?.current ? warnings : [],
        needsConfirmation,
        confirmed,
        /** The name of the storage its data is on, while that isn't there. */
        lost: asNew ? null : (plan?.lost ?? null),
        /** The service's data goes somewhere else, and what is there now stays as an old copy. */
        leavesCopy:
            !asNew &&
            plan !== null &&
            plan.current !== null &&
            place !== null &&
            place !== plan.current,
        /** For the request; null leaves it to the server. */
        storage: asNew && place === OWN ? null : place,
        ready:
            plan !== null &&
            refusal === null &&
            (plan.places.length === 0 || place !== null) &&
            (!needsConfirmation || confirmed),
        pick: (next: string) => {
            if (question !== null) {
                setPicked({ mode: question.mode, place: next });
                setAgreed(null);
            }
        },
        confirm: (yes: boolean) => setAgreed(yes ? `${place}` : null),
        reload: () => client.invalidateQueries({ queryKey: ['restore-plan'] }),
        reset: () => {
            setPicked(null);
            setAgreed(null);
        },
    };
}

export type RestorePlaceState = ReturnType<typeof useRestorePlace>;

export function RestorePlace({ state }: { state: RestorePlaceState }) {
    if (state.error) {
        return (
            <Callout tone="error" title="The storages couldn’t be read">
                {state.error.message}
            </Callout>
        );
    }

    return state.plan === null ? (
        <Skeleton className="h-10 rounded-xl" />
    ) : (
        <RestorePlaceView
            plan={state.plan}
            place={state.place}
            warnings={state.warnings}
            needsConfirmation={state.needsConfirmation}
            confirmed={state.confirmed}
            onPick={state.pick}
            onConfirm={state.confirm}
            onAdded={state.reload}
        />
    );
}

export function RestorePlaceView({
    plan,
    place,
    warnings,
    needsConfirmation,
    confirmed,
    onPick,
    onConfirm,
    onAdded,
}: {
    plan: Plan;
    place: string | null;
    warnings: string[];
    /** One of them needs a yes. */
    needsConfirmation: boolean;
    confirmed: boolean;
    onPick: (place: string) => void;
    onConfirm: (confirmed: boolean) => void;
    onAdded: () => void;
}) {
    const group = useId();
    const [adding, setAdding] = useState(false);
    const choosable = plan.places.length > 0;
    const setUp = plan.canAddStorage && plan.server !== null && (
        <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => setAdding(true)}
        >
            <Plus aria-hidden="true" /> Set up a disk
        </Button>
    );

    return (
        <div className="flex min-w-0 flex-col gap-4">
            {plan.lost !== null && (
                <Callout tone="warning" title={`${plan.lost} isn’t connected`}>
                    The backup can go to another place.
                </Callout>
            )}
            {!choosable && plan.refusal !== null && (
                <Callout
                    tone="error"
                    title="It can’t be restored here"
                    actions={setUp}
                >
                    {plan.refusal}
                </Callout>
            )}
            {choosable && (
                <fieldset className="flex min-w-0 flex-col gap-2.5">
                    <legend className="mb-2.5 type-label">
                        Restore location
                    </legend>
                    {plan.anyServer && (
                        <PlaceOption
                            group={group}
                            value={OWN}
                            checked={place === OWN}
                            onSelect={() => onPick(OWN)}
                            type="own"
                            server={plan.device?.kind}
                            title={
                                plan.server === null
                                    ? 'The server’s built-in disk'
                                    : `${plan.server}’s built-in disk`
                            }
                            detail={
                                plan.server === null
                                    ? 'On the server the first deploy picks'
                                    : 'Next to its other data'
                            }
                            refusal={plan.refusal}
                        />
                    )}
                    {plan.places.map(({ id, server, target }) => (
                        <PlaceOption
                            key={id}
                            group={group}
                            value={id}
                            checked={id === place}
                            onSelect={() => onPick(id)}
                            type={target.place.type}
                            server={plan.device?.kind}
                            title={target.place.name}
                            badge={
                                id === plan.current
                                    ? 'Current location'
                                    : target.recommended && !plan.anyServer
                                      ? 'Recommended'
                                      : null
                            }
                            detail={
                                target.place.freeAfterBytes === null
                                    ? 'Free space not measured yet'
                                    : `${formatBytes(target.place.freeAfterBytes)} free afterwards${plan.anyServer ? `, on ${server}` : ''}`
                            }
                            speed={target.place.speed}
                            refusal={target.refusal}
                        />
                    ))}
                    {(plan.lost !== null ||
                        plan.places.every(
                            (choice) => choice.target.refusal !== null,
                        )) &&
                        setUp && <div>{setUp}</div>}
                </fieldset>
            )}
            {warnings.length > 0 && (
                <Callout tone="warning" title="Check this first">
                    {warnings.join(' ')}
                    {needsConfirmation && (
                        <label className="mt-3 flex cursor-pointer items-center gap-2.5 text-foreground">
                            <Checkbox
                                checked={confirmed}
                                onCheckedChange={(checked) =>
                                    onConfirm(checked === true)
                                }
                            />
                            Restore anyway
                        </label>
                    )}
                </Callout>
            )}
            {adding && plan.server !== null && (
                <SetUpDisk
                    server={plan.server}
                    onClose={() => {
                        setAdding(false);
                        onAdded();
                    }}
                />
            )}
        </div>
    );
}
