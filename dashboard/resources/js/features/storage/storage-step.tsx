import {
    keepPreviousData,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { ServiceGlyph } from '@/components/service-glyph';
import { StorageImage } from '@/components/storage/storage-image';
import { Callout } from '@/components/patterns/callout';
import { Section } from '@/components/patterns/section';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { formatBytes } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { hosts as hostsRoute } from '@/routes/storage';
import { AddStorageDialog } from './add-storage';
import { SpaceBar } from './space-bar';
import { SpeedMark } from './speed';

type Step = App.Data.Storage.StorageStepData;
type Row = App.Data.Storage.StorageStepRowData;
type Service = App.Data.Storage.StorageStepServiceData;
type Place = App.Data.Storage.StoragePlaceData;

const LATER = 'later';
/** The disk itself is attached to the new server; nothing is copied. */
const BRING = 'bring';

/** What a wizard sends with its form. */
export type StorageChoices = {
    places: Record<string, string>;
    confirmed: boolean;
    /** The old server is off, or its disks are detached. */
    sourceOff: boolean;
};

/**
 * The Storage step of a wizard (D170): asks its endpoint what goes where for
 * the choices so far. `ready` is false while something doesn't fit.
 */
export function useStorageStep({
    url,
    target,
    restore,
    enabled = true,
}: {
    url: string;
    /** The server that takes over, where the wizard picks it. */
    target?: string | null;
    /** The services restored from a backup, where the wizard picks them. */
    restore?: string[];
    enabled?: boolean;
}) {
    const [picked, setPicked] = useState<{
        target: string | null | undefined;
        places: Record<string, string>;
        confirmed: boolean;
        sourceOff: boolean;
    }>({ target, places: {}, confirmed: false, sourceOff: false });
    // Another server has other storages: its suggestions count again.
    const current =
        picked.target === target
            ? picked
            : { target, places: {}, confirmed: false, sourceOff: false };
    const client = useQueryClient();
    const query = useQuery({
        queryKey: ['storage-step', url, target, restore, current.places],
        queryFn: ({ signal }) =>
            requestJson<Step>(
                'post',
                url,
                { target, restore, places: current.places },
                signal,
            ),
        enabled: enabled && target !== '',
        placeholderData: keepPreviousData,
        staleTime: 0,
        gcTime: 0,
        retry: false,
    });
    const step = query.data ?? null;

    return {
        step,
        error: query.error,
        loading: query.isPending && query.isFetching,
        choices: {
            places: current.places,
            confirmed: current.confirmed,
            sourceOff: step?.offWarning != null && current.sourceOff,
        } satisfies StorageChoices,
        ready:
            !enabled ||
            (step !== null &&
                !query.isPlaceholderData &&
                (!step.shown ||
                    (step.ok &&
                        (!step.needsConfirmation || current.confirmed) &&
                        (step.offWarning === null || current.sourceOff)))),
        /** `null` takes the choice back: the suggestion counts again. */
        pick: (volumes: string[], place: string | null) =>
            setPicked({
                target,
                places: withChoice(current.places, volumes, place),
                confirmed: false,
                sourceOff: false,
            }),
        confirmOff: (sourceOff: boolean) =>
            setPicked({ ...current, sourceOff }),
        confirm: (confirmed: boolean) => setPicked({ ...current, confirmed }),
        reload: () => client.invalidateQueries({ queryKey: ['storage-step'] }),
    };
}

export function withChoice(
    places: Record<string, string>,
    volumes: string[],
    place: string | null,
): Record<string, string> {
    const kept = Object.entries(places).filter(
        ([volume]) => !volumes.includes(volume),
    );

    return Object.fromEntries([
        ...kept,
        ...(place === null
            ? []
            : volumes.map((volume) => [volume, place] as const)),
    ]);
}

/** The section around the step; nothing when neither server has a storage. */
export function StorageStepSection({
    state,
    title = 'Storage',
}: {
    state: ReturnType<typeof useStorageStep>;
    title?: string;
}) {
    if (state.error) {
        return (
            <Callout tone="error" title="The storages couldn’t be read">
                {state.error.message}
            </Callout>
        );
    }

    if (state.step === null || !state.step.shown) {
        return null;
    }

    return (
        <Section
            title={title}
            description={`Storage location on ${state.step.server}.`}
        >
            <StorageStep
                step={state.step}
                confirmed={state.choices.confirmed}
                onPick={state.pick}
                onConfirm={state.confirm}
                sourceOff={state.choices.sourceOff}
                onSourceOff={state.confirmOff}
                onAdded={state.reload}
            />
        </Section>
    );
}

export function StorageStep({
    step,
    confirmed,
    onPick,
    onConfirm,
    sourceOff = false,
    onSourceOff,
    onAdded,
}: {
    step: Step;
    confirmed: boolean;
    onPick: (volumes: string[], place: string) => void;
    onConfirm: (confirmed: boolean) => void;
    sourceOff?: boolean;
    onSourceOff?: (sourceOff: boolean) => void;
    onAdded: () => void;
}) {
    const [adding, setAdding] = useState(false);
    const services = step.rows.flatMap((row) => row.services);
    // A service with data in two places is left out as a whole.
    const pick = (row: Service[], place: string, whole: Service[]) => {
        // A disk comes along with everything on it, or not at all.
        if (place === BRING || whole.some((item) => item.place === BRING)) {
            onPick(
                whole.flatMap((service) => service.volumes),
                place,
            );

            return;
        }

        const ids = new Set(row.map((service) => service.id));
        const wasOut = row.some((service) => service.place === LATER);
        const affected =
            place === LATER || wasOut
                ? services.filter((service) => ids.has(service.id))
                : row;

        onPick(
            affected.flatMap((service) => service.volumes),
            place,
        );
    };

    return (
        <div className="flex min-w-0 flex-col gap-5">
            <ul className="flex min-w-0 flex-col gap-3">
                {step.rows.map((row) => (
                    <OldPlace
                        key={row.key}
                        row={row}
                        step={step}
                        onPick={pick}
                    />
                ))}
            </ul>

            <div className="flex min-w-0 flex-col gap-3">
                <div className="flex min-h-8 items-center justify-between gap-3">
                    <h3 className="type-label">{step.server} afterwards</h3>
                    {step.canAddStorage && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setAdding(true)}
                        >
                            <Plus aria-hidden="true" /> Set up a disk
                        </Button>
                    )}
                </div>
                <ul className="grid min-w-0 gap-3 sm:grid-cols-2">
                    {step.places.map((place) => (
                        <NewPlace key={place.key} place={place} step={step} />
                    ))}
                </ul>
            </div>

            {step.offWarning !== null && (
                <Callout
                    tone="error"
                    title="Make sure that the old server is off"
                >
                    {step.offWarning}
                    <label className="mt-3 flex cursor-pointer items-start gap-2.5 text-foreground">
                        <Checkbox
                            className="mt-0.5"
                            checked={sourceOff}
                            onCheckedChange={(checked) =>
                                onSourceOff?.(checked === true)
                            }
                        />
                        The disk is detached, or the old server is turned off
                    </label>
                </Callout>
            )}

            {step.needsConfirmation && step.ok && (
                <Callout tone="warning" title="Check this first">
                    {step.warnings.join(' ')}
                    <label className="mt-3 flex cursor-pointer items-center gap-2.5 text-foreground">
                        <Checkbox
                            checked={confirmed}
                            onCheckedChange={(checked) =>
                                onConfirm(checked === true)
                            }
                        />
                        Go on anyway
                    </label>
                </Callout>
            )}

            {adding && (
                <SetUpDisk
                    server={step.server}
                    onClose={() => {
                        setAdding(false);
                        onAdded();
                    }}
                />
            )}
        </div>
    );
}

/** One place on the old server and what it held. */
function OldPlace({
    row,
    step,
    onPick,
}: {
    row: Row;
    step: Step;
    onPick: (services: Service[], place: string, whole: Service[]) => void;
}) {
    const places = [...new Set(row.services.map((service) => service.place))];
    const together = places.length === 1 ? places[0] : null;
    const bytes = row.services.reduce<number | null>(
        (sum, service) =>
            sum === null || service.bytes === null ? null : sum + service.bytes,
        0,
    );

    return (
        <li className="min-w-0 rounded-xl border bg-card shadow-card">
            <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2 py-2.5 pr-4 pl-2 max-sm:[&>[role=combobox]]:ml-2">
                <StorageImage
                    type={row.type}
                    server={step.from.kind}
                    status="offline"
                    size={76}
                />
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="truncate type-body font-medium">
                        {row.name}
                    </span>
                    {bytes !== null && bytes > 0 && (
                        <span className="type-small text-muted-foreground tabular-nums">
                            {formatBytes(bytes)}
                        </span>
                    )}
                </span>
                {row.services.length > 1 && (
                    <PlaceSelect
                        label={`Everything from ${row.name}`}
                        value={together}
                        placeholder={
                            places.length > 1
                                ? 'Different places'
                                : 'Pick a place'
                        }
                        step={step}
                        canBring={row.canBring}
                        onChange={(place) =>
                            onPick(row.services, place, row.services)
                        }
                    />
                )}
            </div>
            {together === BRING && (
                <p className="border-t px-4 py-3 type-small text-muted-foreground">
                    Nothing is copied. Everything on {row.name} stays down until
                    you attach the disk to {step.server}. launchroom says when
                    it is safe to detach.
                </p>
            )}
            <ul className="divide-y border-t">
                {row.services.map((service) => (
                    <li
                        key={service.id}
                        className="flex min-w-0 flex-col gap-1.5 px-4 py-3"
                    >
                        <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2">
                            <span className="flex min-w-[55%] flex-1 items-center gap-2.5 sm:min-w-0">
                                <ServiceGlyph logo={service.logo} />
                                <span className="flex min-w-0 flex-col">
                                    <span className="truncate type-body">
                                        {service.name}
                                    </span>
                                    <span className="type-small text-muted-foreground tabular-nums">
                                        {service.place === BRING
                                            ? 'Moves with the disk'
                                            : service.place === LATER
                                              ? 'Stays recorded, doesn’t start'
                                              : service.empty
                                                ? 'Starts empty'
                                                : service.bytes === null
                                                  ? 'Size not known'
                                                  : formatBytes(service.bytes)}
                                    </span>
                                </span>
                            </span>
                            <PlaceSelect
                                label={`Where ${service.name} goes`}
                                value={service.place}
                                placeholder="Pick a place"
                                invalid={service.refusal !== null}
                                step={step}
                                canBring={
                                    row.canBring && row.services.length === 1
                                }
                                onChange={(place) =>
                                    onPick([service], place, row.services)
                                }
                            />
                        </div>
                        {service.refusal !== null && (
                            <p className="type-small text-destructive">
                                {service.refusal}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
        </li>
    );
}

function PlaceSelect({
    label,
    value,
    placeholder,
    invalid = false,
    step,
    canBring,
    onChange,
}: {
    label: string;
    value: string | null;
    placeholder: string;
    invalid?: boolean;
    step: Step;
    /** The disk can be attached to the new server. */
    canBring: boolean;
    onChange: (place: string) => void;
}) {
    return (
        <Select value={value ?? ''} onValueChange={onChange}>
            <SelectTrigger
                size="sm"
                aria-label={label}
                aria-invalid={invalid}
                className="w-full sm:w-56"
            >
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent align="end">
                {(canBring || value === BRING) && (
                    <>
                        <SelectItem value={BRING}>
                            Bring the disk along
                        </SelectItem>
                        <SelectSeparator />
                    </>
                )}
                {step.places.map((place) => (
                    <SelectItem
                        key={place.key}
                        value={place.key}
                        disabled={place.state !== 'ready' || place.conflict}
                    >
                        {place.name}
                    </SelectItem>
                ))}
                {step.canLeaveOut && (
                    <>
                        <SelectSeparator />
                        <SelectItem value={LATER}>Leave out for now</SelectItem>
                    </>
                )}
            </SelectContent>
        </Select>
    );
}

/** A place on the new server, as full as it is with everything picked for it. */
function NewPlace({ place, step }: { place: Place; step: Step }) {
    // Something picked for it doesn't fit: how much is free now says more.
    const refused = step.rows.some((row) =>
        row.services.some(
            (service) =>
                service.place === place.key && service.refusal !== null,
        ),
    );
    const unusable = place.state !== null && place.state !== 'ready';
    const free = refused ? place.freeBytes : place.freeAfterBytes;
    const arrives =
        place.freeBytes === null || free === null ? 0 : place.freeBytes - free;

    return (
        <li className="flex min-w-0 flex-col gap-3 rounded-xl border bg-card p-4 pt-3">
            <span className="flex min-w-0 items-center gap-3">
                <StorageImage
                    type={place.type}
                    server={step.device.kind}
                    status={place.state === 'ready' ? 'online' : 'offline'}
                    size={64}
                />
                <span className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-body font-medium break-words">
                        {place.name}
                    </span>
                    <span className="type-small text-muted-foreground tabular-nums">
                        {unusable
                            ? place.state === 'missing'
                                ? 'Not connected'
                                : 'Can’t be used right now'
                            : free === null
                              ? 'Free space not measured yet'
                              : `${formatBytes(free)} free${refused ? ' now' : ''}`}
                    </span>
                    {place.speed !== null && <SpeedMark rating={place.speed} />}
                </span>
            </span>
            {!unusable && (
                <SpaceBar
                    total={place.totalBytes}
                    free={free}
                    services={arrives}
                    copies={0}
                />
            )}
        </li>
    );
}

/** "Set up a disk" inside a wizard or a dialog: the add dialog for one server, then back. */
export function SetUpDisk({
    server,
    onClose,
}: {
    /** Its name. */
    server: string;
    onClose: () => void;
}) {
    const { data } = useQuery({
        queryKey: ['storage-hosts'],
        queryFn: ({ signal }) =>
            requestJson<App.Data.Storage.StorageHostData[]>(
                'get',
                hostsRoute().url,
                undefined,
                signal,
            ),
        staleTime: 0,
    });

    return data ? (
        <AddStorageDialog
            servers={data.filter((host) => host.name === server)}
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        />
    ) : (
        <Skeleton className="h-9 rounded-xl" />
    );
}
