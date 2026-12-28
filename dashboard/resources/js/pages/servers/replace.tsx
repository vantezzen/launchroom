import { Form, Head, Link, router } from '@inertiajs/react';
import { DeviceImage } from '@/components/devices/device-image';
import type { DeviceKind } from '@/components/devices/device-image';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { deviceStatus } from '@/features/servers/format';
import { roleLabels, ServerStatus } from '@/features/servers/server-status';
import { create, index, replace as replaceRoute, show } from '@/routes/servers';
import {
    leftOut as leftOutRoute,
    storageStep,
    store,
} from '@/routes/servers/replace';
import {
    StorageStepSection,
    useStorageStep,
} from '@/features/storage/storage-step';
import { ReplacementProgress } from '@/features/servers/replacement-progress';
import {
    ReplacementSourceText,
    sourceOf,
} from '@/features/servers/replacement-source';

type Props = {
    server: App.Data.Servers.ReplaceableServerData;
    candidates: App.Data.Servers.ReplaceableServerData[];
    plan: App.Data.Servers.ReplacementPlanItemData[];
    replacement: App.Data.Servers.ServerReplacementData | null;
    blockedReason: string | null;
    canEnroll: boolean;
    devices?: Record<string, string>;
    /** Candidates that can’t replay archived changes, and why. */
    replayRefusals?: Record<string, string>;
    /** Names of the services the replacement left out. */
    leftOut?: string[];
};

/**
 * Servers → (dead server) → Replace server (docs/14 §5.3): pick a
 * replacement, choose which databases and volumes to restore, see what each
 * loses, follow the progress.
 */
export default function ReplaceServer({
    server,
    candidates,
    plan,
    replacement,
    blockedReason,
    canEnroll,
    devices = {},
    replayRefusals = {},
    leftOut = [],
}: Props) {
    const [target, setTarget] = useState(candidates[0]?.id ?? '');
    const [restore, setRestore] = useState<string[]>(
        plan
            .filter((item) => item.stateful && item.restore !== null)
            .map((item) => item.instanceId),
    );
    const refusal = replayRefusals[target];
    const chosenRestore = restore.filter((id) =>
        plan.some(
            (item) =>
                item.instanceId === id && sourceOf(item, refusal) !== null,
        ),
    );
    const storage = useStorageStep({
        url: storageStep(server.id).url,
        target,
        restore: chosenRestore,
        enabled: replacement === null && blockedReason === null,
    });
    const stateful = plan.filter((item) => item.stateful);
    const stateless = plan.filter((item) => !item.stateful);
    const chosen = candidates.find((candidate) => candidate.id === target);
    const kind = (id: string): DeviceKind =>
        (devices[id] as DeviceKind | undefined) ?? 'unknown';

    return (
        <>
            <Head title={`Replace ${server.name}`} />

            <Page size="narrow">
                <PageHeader
                    title={`Replace ${server.name}`}
                    media={
                        <div className="flex size-20 items-center justify-center rounded-xl border bg-recessed">
                            <DeviceImage
                                device={kind(server.id)}
                                status={deviceStatus(server.status)}
                                size={72}
                            />
                        </div>
                    }
                    description={
                        <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <ServerStatus
                                status={server.status}
                                lastSeenAt={server.lastSeenAt}
                            />
                            <span>
                                {server.roles
                                    .map((role) => roleLabels[role])
                                    .join(', ')}
                            </span>
                        </span>
                    }
                />

                {replacement !== null && (
                    <ReplacementProgress
                        replacement={replacement}
                        oldDevice={kind(server.id)}
                        newDevice={kind(replacement.newServerId)}
                        serving={server.roles.includes('edge')}
                    />
                )}

                {replacement !== null && leftOut.length > 0 && (
                    <LeftOut server={server} target={replacement.newServer} />
                )}

                {replacement === null && blockedReason !== null && (
                    <div className="flex flex-col items-start gap-4 rounded-xl border bg-card p-5 shadow-card">
                        <p className="max-w-[65ch] type-body">
                            {blockedReason}
                        </p>
                        <Button asChild variant="outline" size="sm">
                            <Link href={show(server.id)}>
                                Back to {server.name}
                            </Link>
                        </Button>
                    </div>
                )}

                {replacement === null && blockedReason === null && (
                    <Form
                        {...store.form(server.id)}
                        transform={(data) => ({
                            ...data,
                            replacement: target,
                            restore: chosenRestore,
                            ...storage.choices,
                        })}
                        className="flex flex-col gap-10"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Section
                                    title="1. Replacement server"
                                    description={`It gets ${server.name}’s roles and labels.`}
                                >
                                    {candidates.length === 0 ? (
                                        <p className="type-body text-muted-foreground">
                                            No other server is online yet.
                                        </p>
                                    ) : (
                                        <ChoiceTiles
                                            label="Replacement server"
                                            columns={3}
                                            value={target || null}
                                            onChange={setTarget}
                                            options={candidates.map(
                                                (candidate) => ({
                                                    value: candidate.id,
                                                    label: candidate.name,
                                                    description: candidate.roles
                                                        .map(
                                                            (role) =>
                                                                roleLabels[
                                                                    role
                                                                ],
                                                        )
                                                        .join(', '),
                                                    media: (
                                                        <DeviceImage
                                                            device={kind(
                                                                candidate.id,
                                                            )}
                                                            size={110}
                                                        />
                                                    ),
                                                }),
                                            )}
                                            other={
                                                canEnroll
                                                    ? {
                                                          label: 'Add a new server',
                                                          description:
                                                              'It shows up here once it’s online.',
                                                          onSelect: () =>
                                                              router.visit(
                                                                  create(),
                                                              ),
                                                      }
                                                    : undefined
                                            }
                                        />
                                    )}
                                    <InputError message={errors.replacement} />
                                    <InputError
                                        message={
                                            errors.places ??
                                            errors.sourceOff ??
                                            errors.confirmed
                                        }
                                    />
                                </Section>

                                <Section
                                    title="2. Data"
                                    description="What each database and volume comes back with, and what is lost."
                                >
                                    {stateful.length === 0 ? (
                                        <p className="type-body text-muted-foreground">
                                            No databases or volumes lived on{' '}
                                            {server.name}.
                                        </p>
                                    ) : (
                                        <ul className="flex flex-col divide-y rounded-xl border bg-card shadow-card">
                                            {stateful.map((item) => (
                                                <li
                                                    key={item.instanceId}
                                                    className="flex items-start gap-3 px-5 py-4"
                                                >
                                                    <Checkbox
                                                        id={`restore-${item.instanceId}`}
                                                        className="mt-0.5"
                                                        disabled={
                                                            sourceOf(
                                                                item,
                                                                refusal,
                                                            ) === null
                                                        }
                                                        checked={chosenRestore.includes(
                                                            item.instanceId,
                                                        )}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            setRestore(
                                                                (current) =>
                                                                    checked ===
                                                                    true
                                                                        ? [
                                                                              ...current,
                                                                              item.instanceId,
                                                                          ]
                                                                        : current.filter(
                                                                              (
                                                                                  id,
                                                                              ) =>
                                                                                  id !==
                                                                                  item.instanceId,
                                                                          ),
                                                            )
                                                        }
                                                    />
                                                    <Label
                                                        htmlFor={`restore-${item.instanceId}`}
                                                        className="flex flex-col gap-0.5 font-normal"
                                                    >
                                                        <span className="type-body font-medium">
                                                            {item.name}
                                                        </span>
                                                        <span className="flex flex-col type-small text-muted-foreground">
                                                            <ReplacementSourceText
                                                                item={item}
                                                                refusal={
                                                                    refusal
                                                                }
                                                                lastSeenAt={
                                                                    server.lastSeenAt
                                                                }
                                                            />
                                                        </span>
                                                    </Label>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </Section>

                                <StorageStepSection
                                    state={storage}
                                    title="3. Storage"
                                />

                                <Section
                                    title={`${storage.step?.shown ? 4 : 3}. Other services`}
                                >
                                    <p className="type-body text-muted-foreground">
                                        {stateless.length === 0
                                            ? `No other services ran on ${server.name}.`
                                            : `${stateless.map((item) => item.name).join(', ')} ${stateless.length === 1 ? 'starts' : 'start'} on your other servers once the data is back.`}
                                    </p>
                                </Section>

                                <InputError
                                    message={errors.server ?? errors.general}
                                />
                                <div className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card sm:flex-row sm:items-center">
                                    <p className="min-w-0 flex-1 type-small text-muted-foreground">
                                        {chosen
                                            ? `${server.name}’s key is revoked. If it comes back online, it stops its apps. Its disk isn’t touched.`
                                            : 'Pick a server first.'}
                                    </p>
                                    {/* The rescue path: primary, the key sentence beside it says what ends (U37). */}
                                    <Button
                                        type="submit"
                                        disabled={
                                            processing ||
                                            target === '' ||
                                            !storage.ready
                                        }
                                    >
                                        {processing && <Spinner />}
                                        Replace {server.name}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </Page>
        </>
    );
}

/** What the replacement left out, with the same choice again. */
function LeftOut({
    server,
    target,
}: {
    server: App.Data.Servers.ReplaceableServerData;
    /** The new server's name. */
    target: string;
}) {
    const storage = useStorageStep({ url: storageStep(server.id).url });
    const services = storage.step?.rows.flatMap((row) => row.services) ?? [];
    const anyPicked = services.some((service) => service.place !== 'later');

    return (
        <Form
            {...leftOutRoute.form(server.id)}
            transform={() => storage.choices}
            className="flex flex-col gap-5"
        >
            {({ processing, errors }) => (
                <>
                    <StorageStepSection state={storage} title="Left out" />
                    <InputError message={Object.values(errors)[0]} />
                    <div>
                        <Button
                            type="submit"
                            disabled={
                                processing || !storage.ready || !anyPicked
                            }
                        >
                            {processing && <Spinner />}
                            Restore to {target}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

ReplaceServer.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: props.server.name, href: show(props.server.id) },
        { title: 'Replace', href: replaceRoute(props.server.id) },
    ],
});
