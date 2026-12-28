import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Page, PageHeader } from '@/components/patterns/page';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { DoneRing, StepCard } from '@/components/steps/step-card';
import {
    CutoverDnsStep,
    CutoverImagesStep,
    CutoverServersStep,
} from '@/features/moves/cutover-steps';
import { VolumeDoubts } from '@/features/recovery/volume-doubts';
import { ReplacementProgress } from '@/features/servers/replacement-progress';
import { ReplacementSourceText } from '@/features/servers/replacement-source';
import { finish, rebuild, replace, show, storageStep } from '@/routes/recovery';
import {
    StorageStepSection,
    useStorageStep,
} from '@/features/storage/storage-step';
import { show as serverShow } from '@/routes/servers';

type Props = App.Data.Instance.RecoveryChecklistData;

/**
 * Recovery mode (docs/14 §5.2): after `install.sh --restore`, replace the
 * previous control-plane server, check DNS, follow the restores and
 * re-placements, rebuild images the registry lost, then finish.
 */
export default function Recovery({
    active,
    startedAt,
    previous,
    current,
    plan,
    replacement,
    dashboardHost,
    checks,
    openSteps,
    doubts,
}: Props) {
    // The question about data in two places comes first, when there is one.
    const first = doubts.length > 0 ? 2 : 1;
    const replaced = !openSteps.includes('replace');
    const doneCount = [
        replaced,
        checks.dnsOk,
        checks.imagesOk,
        checks.serversOk,
    ].filter(Boolean).length;
    const [openId, setOpenId] = useState<string | null>(
        openSteps.find((step) => step !== 'restores') ?? null,
    );
    const storage = useStorageStep({
        url: storageStep().url,
        enabled:
            previous !== null &&
            current !== null &&
            replacement === null &&
            previous.status !== 'revoked',
    });
    const restorable = plan.filter(
        (item) => item.stateful && item.restore !== null,
    );

    return (
        <>
            <Head title="Recovery" />

            <Page size="narrow" className="gap-8">
                <PageHeader
                    variant="display"
                    title={active ? 'Restore launchroom' : 'Recovery'}
                    description={
                        active ? (
                            <>
                                launchroom was restored from a backup
                                {startedAt && (
                                    <>
                                        {' '}
                                        <TimeAgo value={startedAt} />
                                    </>
                                )}
                                . Your other servers kept running.
                            </>
                        ) : (
                            'Recovery mode is not active.'
                        )
                    }
                    actions={
                        active ? (
                            <DoneRing done={doneCount} total={4} size={64} />
                        ) : undefined
                    }
                    className="flex-row items-center justify-between"
                />

                <ol className="flex flex-col gap-3">
                    {doubts.length > 0 && (
                        <StepCard
                            id="data"
                            number={1}
                            status="pending"
                            title="Pick the current data"
                            line={`${doubts.length === 1 ? '1 service has' : `${doubts.length} services have`} data in two places`}
                            open={openId === 'data'}
                            onOpen={() => setOpenId('data')}
                        >
                            <VolumeDoubts doubts={doubts} />
                        </StepCard>
                    )}
                    <StepCard
                        id="replace"
                        number={first}
                        status={replaced ? 'done' : 'pending'}
                        title="Replace the old dashboard server"
                        line={
                            replaced
                                ? 'Done'
                                : previous
                                  ? `Its workloads and backups move to ${current?.name ?? 'this server'}.`
                                  : undefined
                        }
                        open={openId === 'replace'}
                        onOpen={() => setOpenId('replace')}
                    >
                        {previous === null ? (
                            <p className="type-body text-muted-foreground">
                                The backup didn’t record which server ran the
                                dashboard before.
                            </p>
                        ) : replacement !== null ? (
                            <ReplacementProgress replacement={replacement} />
                        ) : previous.status === 'revoked' ? (
                            <p className="type-body text-muted-foreground">
                                {previous.name} was already revoked.
                            </p>
                        ) : current === null ? (
                            <p className="type-body text-muted-foreground">
                                This server hasn’t connected yet. Check
                                `./launchroom status` on the new server.
                            </p>
                        ) : (
                            <>
                                <p className="max-w-[65ch] type-body">
                                    <Link
                                        href={serverShow(previous.id)}
                                        className="underline underline-offset-4"
                                    >
                                        {previous.name}
                                    </Link>{' '}
                                    ran the old dashboard. {current.name}{' '}
                                    inherits its roles and labels, its keys are
                                    revoked, its workloads are placed here again
                                    and{' '}
                                    {restorable.length === 0
                                        ? 'no database or volume has a backup to restore'
                                        : `${restorable.length} ${restorable.length === 1 ? 'database or volume is' : 'databases and volumes are'} restored`}
                                    .
                                </p>
                                {plan.length > 0 && (
                                    <ul className="flex flex-col gap-2 type-small text-muted-foreground">
                                        {plan.map((item) => (
                                            <li
                                                key={item.instanceId}
                                                className="flex flex-col"
                                            >
                                                <span className="font-medium text-foreground">
                                                    {item.name}
                                                </span>
                                                {item.stateful ? (
                                                    <ReplacementSourceText
                                                        item={item}
                                                    />
                                                ) : (
                                                    <span>
                                                        Starts here once the
                                                        data is back.
                                                    </span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <StorageStepSection state={storage} />
                                <Form
                                    {...replace.form()}
                                    transform={() => storage.choices}
                                >
                                    {({ processing, errors }) => (
                                        <div className="flex flex-col gap-2">
                                            <div>
                                                <Button
                                                    type="submit"
                                                    disabled={
                                                        processing ||
                                                        !storage.ready
                                                    }
                                                >
                                                    {processing && <Spinner />}
                                                    Replace {
                                                        previous.name
                                                    } with{' '}
                                                    {current.name}
                                                </Button>
                                            </div>
                                            {(errors.replace ??
                                                errors.places ??
                                                errors.confirmed ??
                                                errors.general) && (
                                                <p className="type-small text-destructive">
                                                    {errors.replace ??
                                                        errors.places ??
                                                        errors.confirmed ??
                                                        errors.general}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </Form>
                            </>
                        )}
                    </StepCard>

                    <CutoverDnsStep
                        checks={checks}
                        number={first + 1}
                        open={openId === 'dns'}
                        onOpen={() => setOpenId('dns')}
                        onCheck={() => router.reload({ only: ['checks'] })}
                    >
                        <p className="max-w-[65ch] type-body text-muted-foreground">
                            {checks.expectedAddresses.length > 0
                                ? `Point ${dashboardHost ?? 'the dashboard'} and your apps domain at ${checks.expectedAddresses.join(', ')}. If the hostname stays the same, your servers reconnect automatically.`
                                : 'No edge server has a public address yet.'}
                        </p>
                    </CutoverDnsStep>

                    <CutoverImagesStep
                        checks={checks}
                        number={first + 2}
                        open={openId === 'images'}
                        onOpen={() => setOpenId('images')}
                        onCheck={() =>
                            router.visit(show({ query: { images: 1 } }), {
                                preserveScroll: true,
                            })
                        }
                        title="Rebuild lost images"
                        rebuild={rebuild.form()}
                    >
                        Unless the registry kept its images on S3, they’re gone.
                        Services are rebuilt from their recorded commits.
                    </CutoverImagesStep>

                    <CutoverServersStep
                        checks={checks}
                        number={first + 3}
                        open={openId === 'servers'}
                        onOpen={() => setOpenId('servers')}
                        title="Reconnect your other servers"
                        notSeen="Not seen since the restore. If the dashboard URL changed, set LR_CONTROL_PLANE_URL in launchroomd/.env on that server and restart launchroom there."
                    />
                </ol>

                {active && (
                    <Form {...finish.form()}>
                        {({ processing }) => (
                            <div className="flex flex-wrap items-center gap-3">
                                <Button
                                    type="submit"
                                    variant={
                                        openSteps.length === 0
                                            ? 'default'
                                            : 'outline'
                                    }
                                    disabled={processing}
                                >
                                    {processing && <Spinner />}
                                    Finish recovery
                                </Button>
                                {openSteps.length > 0 && (
                                    <span className="type-small text-muted-foreground">
                                        Some steps are still open. Finishing now
                                        records that in the audit log.
                                    </span>
                                )}
                            </div>
                        )}
                    </Form>
                )}
            </Page>
        </>
    );
}

Recovery.layout = {
    breadcrumbs: [{ title: 'Recovery', href: show() }],
};
