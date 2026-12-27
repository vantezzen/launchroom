import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import { DeviceImage } from '@/components/devices/device-image';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { MetaDivider, MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { Callout } from '@/components/patterns/callout';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { ConfirmForm } from '@/features/moves/confirm-form';
import { ActionRow } from '@/features/moves/continue-command';
import { DnsRecords } from '@/features/moves/dns-records';
import { MoveBlockers } from '@/features/moves/move-blockers';
import { AcceptImages, MovePlanView } from '@/features/moves/move-plan';
import { MoveProgress } from '@/features/moves/move-progress';
import { TypedConfirm } from '@/features/moves/typed-confirm';
import type { MoveBlockerData } from '@/features/moves/types';
import { deviceStatus } from '@/features/servers/format';
import { HandoverPanel } from '@/features/storage/handover-panel';
import { roleLabels, ServerStatus } from '@/features/servers/server-status';
import { edit as moveLaunchroom } from '@/routes/move';
import {
    create,
    index,
    move as moveRoute,
    replace as replaceRoute,
    show,
} from '@/routes/servers';
import {
    cancel,
    retire,
    retry,
    stop,
    storageStep,
    store,
} from '@/routes/servers/move';
import {
    StorageStepSection,
    useStorageStep,
    withChoice,
} from '@/features/storage/storage-step';
import { longestStop, withoutLeftOut } from '@/features/moves/shape';
import { useLiveProps } from '@/hooks/use-live-props';
import { formatEstimate, formatMemory } from '@/lib/format';
import { vocabulary } from '@/lib/vocabulary';

type Props = {
    server: App.Data.Moves.MoveServerData;
    candidates: App.Data.Moves.MoveServerData[];
    targetId: string | null;
    plan: App.Data.Moves.MovePlanData | null;
    /** Deferred: the DNS records with live checks. */
    dns?: App.Data.Moves.MoveDnsRecordData[];
    move: App.Data.Moves.ServerMoveData | null;
    canEnroll: boolean;
    /** While the move is ready: what makes Retire refuse. */
    retireBlockers?: MoveBlockerData[];
    /** Disks that are attached to the new server instead of copied. */
    handovers?: App.Data.Moves.HandoverData[];
};

/** ["Run apps and Serve traffic", "linux/amd64", "40 GB free"]. */
function describe(server: App.Data.Moves.MoveServerData): string[] {
    return [
        new Intl.ListFormat('en', { type: 'conjunction' }).format(
            server.roles.map((role) => roleLabels[role]),
        ),
        server.platform,
        server.diskFreeMb !== null
            ? `${formatMemory(server.diskFreeMb)} free`
            : null,
    ].filter((part): part is string => part !== null && part !== '');
}

/**
 * Servers → (server) → Move to another server (docs/14 §13.2): pick the
 * server that takes over, review what moves and what stops briefly, start,
 * follow each service, switch DNS and retire the old server.
 */
export default function MoveServer({
    server,
    candidates,
    targetId,
    plan: wholePlan,
    dns,
    move,
    canEnroll,
    retireBlockers = [],
    handovers = [],
}: Props) {
    const status =
        move === null ? null : vocabulary.Moves.ServerMoveStatus[move.status];
    const open = status?.isOpen ?? false;
    const [backupFirst, setBackupFirst] = useState(false);
    const [acceptImages, setAcceptImages] = useState(false);
    const storage = useStorageStep({
        url: storageStep(server.id).url,
        target: wholePlan?.target?.id ?? '',
        enabled: wholePlan?.target != null,
    });
    const plan =
        wholePlan === null
            ? null
            : withoutLeftOut(wholePlan, storage.choices.places);
    const longest = plan === null ? null : longestStop(plan);
    // The plan is the server's: what is left out also changes what stops the move.
    const pickPlace = (volumes: string[], place: string | null) => {
        storage.pick(volumes, place);

        const places = withChoice(storage.choices.places, volumes, place);

        router.reload({
            only: ['plan'],
            data: {
                target: wholePlan?.target?.id,
                later: Object.keys(places).filter(
                    (volume) =>
                        places[volume] === 'later' ||
                        places[volume] === 'bring',
                ),
            },
            preserveUrl: true,
        });
    };

    useLiveProps(['move', 'server', 'retireBlockers', 'handovers'], {
        while: status?.isAdvancing ?? false,
        everyMs: 3000,
    });

    const pickTarget = (id: string) =>
        router.visit(moveRoute(server.id, { query: { target: id } }), {
            only: ['plan', 'targetId', 'dns'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });

    const records = plan?.dns ?? dns ?? [];
    const offline = vocabulary.ServerStatus[server.status].isDown;

    return (
        <>
            <Head title={`Move ${server.name}`} />

            <Page size="narrow" className="gap-10">
                <PageHeader
                    title={`Move ${server.name}`}
                    media={
                        <div className="flex size-20 items-center justify-center rounded-xl border bg-recessed">
                            <DeviceImage
                                device={server.device}
                                status={deviceStatus(server.status)}
                                size={72}
                            />
                        </div>
                    }
                    description={
                        <MetaLine>
                            <ServerStatus status={server.status} />
                            {describe(server)}
                        </MetaLine>
                    }
                />

                {move !== null && (
                    <>
                        {handovers.map((child) => (
                            <HandoverPanel
                                key={child.id}
                                move={child}
                                canManage
                            />
                        ))}
                        <MoveProgress
                            move={move}
                            retryForm={(item) =>
                                retry.form({
                                    server: server.id,
                                    move: move.id,
                                    item,
                                })
                            }
                            stopForm={(item) =>
                                stop.form({
                                    server: server.id,
                                    move: move.id,
                                    item,
                                })
                            }
                        />

                        {move.controlPlane ? (
                            <div className="flex flex-col items-start gap-3 rounded-xl border bg-card p-5 shadow-card">
                                <p className="type-body">
                                    This move is part of moving launchroom to a
                                    new server. Follow and finish it there.
                                </p>
                                <Button asChild variant="outline" size="sm">
                                    <Link href={moveLaunchroom()}>
                                        Open Move launchroom
                                    </Link>
                                </Button>
                            </div>
                        ) : (
                            open && (
                                <>
                                    <Section
                                        title="DNS"
                                        description={
                                            records.length > 0
                                                ? `Change these records to the addresses shown before you retire ${server.name}.`
                                                : undefined
                                        }
                                        actions={
                                            records.length > 0 ? (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.reload({
                                                            only: ['dns'],
                                                        })
                                                    }
                                                >
                                                    Check again
                                                </Button>
                                            ) : undefined
                                        }
                                    >
                                        <DnsRecords
                                            records={records}
                                            live={dns}
                                        />
                                    </Section>

                                    {move.status === 'ready' &&
                                        retireBlockers.length > 0 && (
                                            <MoveBlockers
                                                blockers={retireBlockers}
                                            >
                                                {server.name} can’t retire until
                                                nothing is left on it. Open each
                                                one to move or stop it.
                                            </MoveBlockers>
                                        )}

                                    <div className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card sm:flex-row sm:items-center">
                                        <p className="min-w-0 flex-1 type-small text-muted-foreground">
                                            {move.status === 'ready' &&
                                            retireBlockers.length > 0
                                                ? `The rest runs on ${move.target.name}. End the move to keep using ${server.name} for what is left.`
                                                : move.status === 'ready'
                                                  ? `Everything runs on ${move.target.name}. Retiring gives it ${server.name}’s roles and labels and stops ${server.name}. Its disk isn’t touched.`
                                                  : move.status === 'cancelling'
                                                    ? 'Cancelling. Services that already moved stay on the new server.'
                                                    : `Cancelling moves the service that is being copied back. Services that already moved stay on ${move.target.name}.`}
                                        </p>
                                        <div className="flex flex-wrap gap-2">
                                            {move.status === 'running' && (
                                                <ConfirmForm
                                                    title="Cancel the move?"
                                                    consequence={`The service being copied goes back to ${server.name} with its data, and ${server.name} takes new work again.`}
                                                    confirmLabel="Cancel move"
                                                    form={cancel.form({
                                                        server: server.id,
                                                        move: move.id,
                                                    })}
                                                >
                                                    <Button variant="destructive">
                                                        Cancel move
                                                    </Button>
                                                </ConfirmForm>
                                            )}
                                            {move.status === 'ready' &&
                                                retireBlockers.length > 0 && (
                                                    <ConfirmForm
                                                        title="End the move?"
                                                        consequence={`What moved stays on ${move.target.name}. What is left stays on ${server.name}, which takes new work again.`}
                                                        confirmLabel="End move"
                                                        tone="default"
                                                        form={cancel.form({
                                                            server: server.id,
                                                            move: move.id,
                                                        })}
                                                    >
                                                        <Button variant="outline">
                                                            End move
                                                        </Button>
                                                    </ConfirmForm>
                                                )}
                                            {move.status === 'ready' && (
                                                <ActionRow
                                                    reason={
                                                        retireBlockers.length >
                                                        0
                                                            ? 'Possible once nothing is left on it.'
                                                            : null
                                                    }
                                                >
                                                    <TypedConfirm
                                                        trigger={`Retire ${server.name}`}
                                                        title={`Retire ${server.name}?`}
                                                        object={{
                                                            name: server.name,
                                                            detail: `to ${move.target.name}`,
                                                        }}
                                                        goesHeading="Ends"
                                                        goes={[
                                                            `${server.name}’s apps stop`,
                                                            'Its key is revoked',
                                                            'Traffic that still reaches it fails, so switch DNS first',
                                                        ]}
                                                        kept={[
                                                            `Everything that moved keeps running on ${move.target.name}`,
                                                            `${move.target.name} takes over its roles and labels`,
                                                            'Its disk isn’t touched',
                                                        ]}
                                                        description={null}
                                                        expected={server.name}
                                                        confirmLabel="Retire server"
                                                        form={retire.form({
                                                            server: server.id,
                                                            move: move.id,
                                                        })}
                                                        disabled={
                                                            retireBlockers.length >
                                                            0
                                                        }
                                                        destructive
                                                    />
                                                </ActionRow>
                                            )}
                                        </div>
                                    </div>
                                </>
                            )
                        )}
                    </>
                )}

                {!open && server.isControlPlane && (
                    <div className="flex flex-col items-start gap-3 rounded-xl border bg-card p-5 shadow-card">
                        <p className="max-w-[65ch] type-body">
                            {server.name} runs the dashboard. Moving it moves
                            launchroom itself: the dashboard, every app,
                            database and volume.
                        </p>
                        <Button asChild size="sm">
                            <Link href={moveLaunchroom()}>
                                Move launchroom to a new server
                            </Link>
                        </Button>
                    </div>
                )}

                {/* A move copies data off a running server: an offline one is a Replace, said first (U37). */}
                {!open && !server.isControlPlane && offline && (
                    <Callout
                        tone="error"
                        title={`${server.name} is offline`}
                        actions={
                            <>
                                <Button asChild size="sm">
                                    <Link href={replaceRoute(server.id)}>
                                        Replace server
                                    </Link>
                                </Button>
                                <Button asChild size="sm" variant="ghost">
                                    <Link href={show(server.id)}>
                                        Back to {server.name}
                                    </Link>
                                </Button>
                            </>
                        }
                    >
                        A move copies data off a running server. For a server
                        that is gone, Replace starts its apps on another server
                        and brings its data back from backups.
                    </Callout>
                )}

                {!open && !server.isControlPlane && !offline && (
                    <>
                        {move !== null && <hr className="border-border" />}

                        <Section
                            title="Target server"
                            description={`Runs everything that runs on ${server.name} today.`}
                        >
                            {candidates.length === 0 ? (
                                <p className="type-body text-muted-foreground">
                                    No other server is online yet.
                                </p>
                            ) : (
                                <ChoiceTiles
                                    label="Target server"
                                    columns={3}
                                    value={targetId}
                                    onChange={pickTarget}
                                    options={candidates.map((candidate) => ({
                                        value: candidate.id,
                                        label: candidate.name,
                                        description:
                                            describe(candidate).join(', '),
                                        media: (
                                            <DeviceImage
                                                device={candidate.device}
                                                size={110}
                                            />
                                        ),
                                    }))}
                                    other={
                                        canEnroll
                                            ? {
                                                  label: 'Add a new server',
                                                  description:
                                                      'It shows up here once it’s online.',
                                                  onSelect: () =>
                                                      router.visit(create()),
                                              }
                                            : undefined
                                    }
                                />
                            )}
                        </Section>

                        {plan !== null && plan.target === null && (
                            <>
                                {plan.blockers.length > 0 ? (
                                    <MovePlanView plan={plan} />
                                ) : (
                                    <p className="type-body text-muted-foreground">
                                        Pick a server to see what moves.
                                    </p>
                                )}
                            </>
                        )}

                        {plan !== null && plan.target !== null && (
                            <>
                                <MovePlanView
                                    plan={plan}
                                    onCheckAgain={() =>
                                        router.reload({ only: ['plan'] })
                                    }
                                    onLeaveOut={(item, out) =>
                                        pickPlace(
                                            item.volumes,
                                            out ? 'later' : null,
                                        )
                                    }
                                />

                                <StorageStepSection
                                    state={{ ...storage, pick: pickPlace }}
                                />

                                {plan.dns.length > 0 && (
                                    <Section
                                        title="DNS"
                                        description={`Once ${plan.source.name} is retired, these records must point at the addresses shown. Lower their TTL now so the switch is fast.`}
                                    >
                                        <DnsRecords
                                            records={plan.dns}
                                            live={dns}
                                        />
                                    </Section>
                                )}

                                <div className="flex flex-col gap-5 rounded-xl border bg-card p-5 shadow-card">
                                    <AcceptImages
                                        images={plan.unknownImages}
                                        accepted={acceptImages}
                                        onChange={setAcceptImages}
                                    />
                                    {plan.canBackUpFirst && (
                                        <div className="flex items-start gap-3">
                                            <Checkbox
                                                id="backup-first"
                                                className="mt-0.5"
                                                checked={backupFirst}
                                                onCheckedChange={(checked) =>
                                                    setBackupFirst(
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor="backup-first"
                                                className="flex flex-col gap-0.5 font-normal"
                                            >
                                                <span className="type-body font-medium">
                                                    Back up each database and
                                                    volume first
                                                </span>
                                                <span className="type-small text-muted-foreground">
                                                    Takes a fresh backup right
                                                    before each one stops.
                                                    Optional, since the move
                                                    copies data directly.
                                                </span>
                                            </Label>
                                        </div>
                                    )}
                                    <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                                        <div className="flex min-w-0 flex-1 flex-col gap-1">
                                            <p className="flex min-w-0 flex-wrap items-center gap-2 type-small text-muted-foreground">
                                                <span>{server.name}</span>
                                                <ArrowRight
                                                    aria-hidden="true"
                                                    className="size-3.5"
                                                />
                                                <span>{plan.target.name}</span>
                                                <MetaDivider />
                                                <span>
                                                    {plan.downtimeSeconds === 0
                                                        ? 'No downtime'
                                                        : `Downtime ${formatEstimate(plan.downtimeSeconds)}`}
                                                </span>
                                            </p>
                                            {plan.blockers.length > 0 && (
                                                <p className="type-small">
                                                    Fix{' '}
                                                    {plan.blockers.length === 1
                                                        ? 'the blocker'
                                                        : 'the blockers'}{' '}
                                                    above to start.
                                                </p>
                                            )}
                                        </div>
                                        <TypedConfirm
                                            trigger="Start the move"
                                            title={`Move ${server.name} to ${plan.target.name}?`}
                                            description={
                                                <>
                                                    <span>
                                                        Apps without data move
                                                        first, without downtime.
                                                        Then the ones with data
                                                        stop one at a time, each
                                                        for its whole copy.{' '}
                                                        {longest !== null &&
                                                            `The longest is ${longest.service}, down ${formatEstimate(longest.downtimeSeconds)}.`}
                                                    </span>
                                                    <span>
                                                        {server.name} keeps
                                                        running until you retire
                                                        it.
                                                    </span>
                                                </>
                                            }
                                            expected={server.name}
                                            confirmLabel="Start the move"
                                            form={store.form(server.id)}
                                            data={{
                                                target: plan.target.id,
                                                backupFirst,
                                                acceptImages,
                                                ...storage.choices,
                                            }}
                                            disabled={
                                                plan.blockers.length > 0 ||
                                                (plan.unknownImages.length >
                                                    0 &&
                                                    !acceptImages) ||
                                                !storage.ready
                                            }
                                        />
                                    </div>
                                </div>
                            </>
                        )}

                        <div>
                            <Button asChild variant="ghost" size="sm">
                                <Link href={show(server.id)}>
                                    Back to {server.name}
                                </Link>
                            </Button>
                        </div>
                    </>
                )}
            </Page>
        </>
    );
}

MoveServer.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: props.server.name, href: show(props.server.id) },
        { title: 'Move', href: moveRoute(props.server.id) },
    ],
});
