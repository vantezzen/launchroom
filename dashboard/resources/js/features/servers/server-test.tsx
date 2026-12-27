import { Form, router } from '@inertiajs/react';
import { Cpu, HardDrive } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { LearnMore } from '@/components/patterns/learn-more';
import { Section } from '@/components/patterns/section';
import { Status, StatusIcon, healthCheckState } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { useLiveProps } from '@/hooks/use-live-props';
import { cn } from '@/lib/utils';
import { dismiss, store } from '@/routes/servers/test';

type Test = App.Data.Servers.ServerTestData;
type Line = App.Data.Servers.ServerTestLineData;

const DOCS = 'servers/server-performance#test-this-server';

/** What the test does and costs, said before it starts (D168). */
const COST =
    'Takes about a minute. Apps on this server run slower while it runs.';

function running(test: Test | null | undefined): boolean {
    return test?.task?.status === 'pending' || test?.task?.status === 'leased';
}

function useRun(serverId: string) {
    const [busy, setBusy] = useState(false);
    const run = () => {
        setBusy(true);
        router.post(
            store(serverId).url,
            {},
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return { busy, run };
}

/**
 * The one-time offer after a server connected (D168): never automatic,
 * dismissible, gone once a test ran.
 */
export function ServerTestOffer({
    serverId,
    serverName,
    test,
}: {
    serverId: string;
    serverName: string;
    test: Test | null | undefined;
}) {
    const { busy, run } = useRun(serverId);

    if (!test?.offer) {
        return null;
    }

    return (
        <section
            aria-labelledby="server-test-offer"
            className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card sm:flex-row sm:items-start"
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg border bg-background text-muted-foreground">
                <Cpu aria-hidden="true" className="size-5" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h2 id="server-test-offer" className="type-label">
                    Test the performance of {serverName}
                </h2>
                <p className="max-w-[65ch] type-small text-muted-foreground">
                    Measures its CPU and disk against a dedicated server and
                    checks whether other customers of the host slow it down.{' '}
                    {COST}
                </p>
            </div>
            <div className="flex shrink-0 items-center gap-2">
                <Form
                    {...dismiss.form(serverId)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="ghost"
                            size="sm"
                            disabled={processing}
                        >
                            Not now
                        </Button>
                    )}
                </Form>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    onClick={run}
                >
                    Test this server
                </Button>
            </div>
        </section>
    );
}

function Tile({ line }: { line: Line }) {
    const warn = line.state === 'warning';

    return (
        <li className="flex min-w-0 flex-col gap-1 rounded-lg border bg-background p-4">
            <span className="flex items-center gap-1.5 type-small text-muted-foreground">
                {warn && <StatusIcon state="warning" />}
                {line.label}
            </span>
            <span className="type-heading tabular-nums">{line.value}</span>
            <span
                className={cn(
                    'type-small',
                    warn ? 'text-foreground' : 'text-muted-foreground',
                )}
            >
                {line.detail}
            </span>
        </li>
    );
}

function Group({
    icon,
    title,
    lines,
    note,
}: {
    icon: ReactNode;
    title: string;
    lines: Line[];
    note?: string | null;
}) {
    if (lines.length === 0 && !note) {
        return null;
    }

    return (
        <div className="flex flex-col gap-3">
            <h3 className="flex items-center gap-2 type-label">
                <span aria-hidden="true" className="text-muted-foreground">
                    {icon}
                </span>
                {title}
            </h3>
            {lines.length > 0 && (
                <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    {lines.map((line) => (
                        <Tile key={line.key} line={line} />
                    ))}
                </ul>
            )}
            {note && <p className="type-small text-muted-foreground">{note}</p>}
        </div>
    );
}

/**
 * Overview → Server test (D168, docs/15 §2.7): "Test this server" on
 * request, then the result in plain words against the documented
 * reference (a dedicated server core, common disks), with the date.
 */
export function ServerTestSection({
    serverId,
    test,
    live = true,
}: {
    serverId: string;
    test: Test | null | undefined;
    /** Reload `serverTest` while a test runs (off in the design gallery). */
    live?: boolean;
}) {
    const { busy, run } = useRun(serverId);
    const active = running(test);

    useLiveProps(['serverTest'], { while: live && active, everyMs: 4000 });

    if (!test) {
        return null;
    }

    const report = test.report;
    const task = test.task;
    const failed =
        !active &&
        (task?.status === 'failed' || task?.status === 'cancelled') &&
        (report === null ||
            (task.requestedAt !== null &&
                Date.parse(task.requestedAt) > Date.parse(report.testedAt)));
    const button = test.canRun && (
        <Button
            variant="outline"
            size="sm"
            disabled={busy || active}
            onClick={run}
        >
            {report ? 'Test again' : 'Test this server'}
        </Button>
    );

    return (
        <Section
            id="server-test"
            className="scroll-mt-20"
            title="Server test"
            description={
                report ? (
                    <>
                        Tested <TimeAgo value={report.testedAt} />
                    </>
                ) : undefined
            }
            actions={report ? button : undefined}
        >
            <div className="flex flex-col gap-6 rounded-xl border bg-card p-6 shadow-card">
                {active && (
                    <Status
                        state="progress"
                        label="Testing"
                        detail="Takes about a minute"
                    />
                )}
                {failed && (
                    <Status
                        state="failed"
                        label="The test didn’t finish"
                        detail={task?.error ?? undefined}
                    />
                )}

                {report ? (
                    <>
                        <div className="flex items-start gap-3">
                            <StatusIcon
                                state={healthCheckState[report.state].state}
                                className="mt-1"
                            />
                            <p className="type-body font-medium">
                                {report.headline}
                            </p>
                        </div>
                        <Group
                            icon={<Cpu className="size-4" />}
                            title="CPU"
                            lines={report.cpu}
                        />
                        <Group
                            icon={<HardDrive className="size-4" />}
                            title="Disk"
                            lines={report.disk}
                            note={report.diskSkipped}
                        />
                        <p className="type-small text-muted-foreground">
                            Compared with a dedicated server core and common
                            disks.{' '}
                            <LearnMore page={DOCS}>
                                How the test works
                            </LearnMore>
                        </p>
                    </>
                ) : (
                    !active && (
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <p className="max-w-[65ch] type-small text-muted-foreground">
                                Measures how fast the CPU and disk are, and
                                whether other customers of the host slow this
                                server down. {COST}
                            </p>
                            {button}
                        </div>
                    )
                )}
                {test.unavailable && (
                    <p className="type-small text-muted-foreground">
                        {test.unavailable}
                    </p>
                )}
            </div>
        </Section>
    );
}
