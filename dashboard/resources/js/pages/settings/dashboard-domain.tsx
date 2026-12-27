import { Form, Head, router } from '@inertiajs/react';
import {
    ChevronRight,
    Globe,
    LockKeyhole,
    Minus,
    RotateCcw,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CopyValue } from '@/components/copy-value';
import InputError from '@/components/input-error';
import { MetaLine } from '@/components/patterns/meta-line';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { StatusPill } from '@/components/status';
import { StepMarker } from '@/components/steps/step-marker';
import type { StepMarkerStatus } from '@/components/steps/step-marker';
import type { StatusState } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import {
    destroy,
    activate,
    check,
    revert,
    store,
} from '@/routes/dashboard-domain';
import {
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
    useDocsUrl,
} from '@/components/settings/settings-card';
import SettingsLayout from '@/features/settings/settings-layout';
import { useLiveProps } from '@/hooks/use-live-props';

type Settings = App.Data.Instance.DashboardDomainSettingsData;
type Change = App.Data.Instance.DashboardDomainChangeData;
type Step = App.Data.Instance.DashboardDomainStepData;

const stepTitles: Record<string, { title: string; waiting: string }> = {
    dns: {
        title: 'Point DNS at this server',
        waiting: 'Waiting for the record to show up',
    },
    certificate: {
        title: 'Get a certificate',
        waiting: 'Caddy is getting one from Let’s Encrypt',
    },
    https: {
        title: 'Test HTTPS',
        waiting: 'Testing once the certificate is there',
    },
};

const serverStates: Record<string, { label: string; state: StatusState }> = {
    adopted: { label: 'Uses the new address', state: 'active' },
    configured: { label: 'Uses its install address', state: 'idle' },
    fallback: { label: 'On its fallback', state: 'warning' },
    pending: { label: 'Checking the new address', state: 'progress' },
    refused: { label: 'Stays on its address', state: 'idle' },
    unknown: { label: 'No report yet', state: 'idle' },
};

function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

/**
 * Settings → Dashboard domain (docs/05 §4.1, docs/08 §17), instance
 * owners: enter a domain, point DNS here, let Caddy get a certificate,
 * test HTTPS, then switch. One guided flow; the steps update by
 * themselves while the domain is being set up.
 */
export default function DashboardDomain({ settings }: { settings: Settings }) {
    const { change } = settings;
    const waiting = change !== null && change.status === 'pending';
    useLiveProps(['settings'], { while: waiting, everyMs: 5000 });

    return (
        <>
            <Head title="Dashboard domain" />

            <CurrentAddress settings={settings} />

            {change === null ? (
                <NewDomain settings={settings} />
            ) : (
                <ChangeFlow settings={settings} change={change} />
            )}

            {settings.legacy.length > 0 && (
                <EarlierAddresses settings={settings} />
            )}

            {settings.servers.length > 0 &&
                (settings.current.switched || settings.legacy.length > 0) && (
                    <ServerAddresses settings={settings} />
                )}

            {settings.githubApps.length > 0 &&
                (settings.current.switched || change?.status === 'ready') && (
                    <GitHubApps settings={settings} />
                )}

            {/* A safety net, not a task: a quiet disclosure at the end (U37). */}
            <details className="group flex flex-col gap-3">
                <summary className="inline-flex w-fit cursor-pointer list-none items-center gap-1 rounded-md type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                    <ChevronRight
                        aria-hidden="true"
                        className="size-3.5 transition-transform duration-fast group-open:rotate-90"
                    />
                    Locked out of the dashboard?
                </summary>
                <div className="mt-3 flex flex-col gap-2">
                    <p className="type-small text-muted-foreground">
                        Run this on the dashboard’s server to go back to the
                        install address.
                    </p>
                    <CopyValue
                        value={settings.resetCommand}
                        label="reset command"
                    />
                </div>
            </details>
        </>
    );
}

function CurrentAddress({ settings }: { settings: Settings }) {
    const { current } = settings;
    const secure = current.https && !current.ip;
    const Icon = secure ? LockKeyhole : Globe;

    return (
        <div className="overflow-hidden rounded-xl border bg-card shadow-card">
            <div className="flex flex-col gap-5 p-6 sm:flex-row sm:items-start sm:justify-between">
                <div className="flex min-w-0 items-start gap-4">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-full bg-recessed">
                        <Icon
                            aria-hidden="true"
                            className="size-5 text-muted-foreground"
                        />
                    </span>
                    <div className="flex min-w-0 flex-col gap-1">
                        <h2 className="type-stat break-all">{current.host}</h2>
                        <MetaLine className="type-body text-muted-foreground">
                            {current.switched
                                ? 'Your dashboard’s own domain'
                                : 'The address launchroom was installed with'}
                            {secure ? 'HTTPS' : 'No certificate'}
                        </MetaLine>
                    </div>
                </div>
                {settings.switchBackTo !== null && (
                    <SwitchBack target={settings.switchBackTo} />
                )}
            </div>
            <div className="border-t bg-recessed px-6 py-3 type-small text-muted-foreground">
                {current.switched && current.switchedAt ? (
                    <>
                        Switched <TimeAgo value={current.switchedAt} />. It was{' '}
                        <span className="type-mono-small">
                            {current.installUrl}
                        </span>{' '}
                        at install.
                    </>
                ) : (
                    <>
                        Changing this address doesn’t affect your apps’ domains.
                    </>
                )}
            </div>
        </div>
    );
}

function NewDomain({ settings }: { settings: Settings }) {
    const docsUrl = useDocsUrl();
    return (
        <SettingsCard
            title={
                settings.current.switched
                    ? 'Move to another domain'
                    : 'Use your own domain'
            }
            description="A name like dash.example.com, with HTTPS from Let’s Encrypt. Nothing changes until you switch."
            footer={
                <>
                    Use a different name than your apps’ domain, so apps can’t
                    read the dashboard’s cookies.{' '}
                    <LearnMore href={docsUrl('operations/dashboard-domain')} />
                </>
            }
        >
            <SettingsBody>
                <Form
                    {...store.form()}
                    options={{ preserveScroll: true }}
                    // With a reason beside the button, both go below the field: in one row they would squeeze it.
                    className={cn(
                        'flex flex-col gap-3',
                        settings.routable && 'sm:flex-row sm:items-start',
                    )}
                    disableWhileProcessing
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid flex-1 gap-2">
                                <Label
                                    htmlFor="dashboard-hostname"
                                    className="sr-only"
                                >
                                    Domain
                                </Label>
                                <Input
                                    id="dashboard-hostname"
                                    name="hostname"
                                    placeholder="dash.example.com"
                                    autoComplete="off"
                                    spellCheck={false}
                                    className="font-mono"
                                    required
                                />
                                <InputError message={errors.hostname} />
                            </div>
                            {/* Disabled with the reason beside it while the HTTPS test can't pass here (U37). */}
                            <ReasonHint
                                reason={
                                    settings.routable
                                        ? undefined
                                        : 'This install doesn’t serve the dashboard through its own server yet, so HTTPS can’t be checked here.'
                                }
                            >
                                <Button
                                    type="submit"
                                    disabled={processing || !settings.routable}
                                >
                                    {processing && <Spinner />}
                                    Continue
                                </Button>
                            </ReasonHint>
                        </>
                    )}
                </Form>
            </SettingsBody>
        </SettingsCard>
    );
}

function markerOf(state: string): StepMarkerStatus {
    return state === 'done' || state === 'failed' || state === 'waiting'
        ? state
        : 'todo';
}

function StepRow({
    step,
    number,
    children,
}: {
    step: Step;
    number: number;
    children?: ReactNode;
}) {
    const text = stepTitles[step.key];
    const line =
        step.state === 'done'
            ? step.key === 'certificate'
                ? 'Issued'
                : (step.detail ?? 'Done')
            : step.state === 'blocked'
              ? 'After the step above'
              : step.state === 'failed'
                ? (step.detail ?? 'Needs a fix')
                : (step.detail ?? text.waiting);

    return (
        <li className="flex gap-4 px-5 py-4">
            <StepMarker status={markerOf(step.state)} number={number} />
            <div className="flex min-w-0 flex-1 flex-col gap-3 pt-1">
                <div className="flex flex-col gap-0.5">
                    <p
                        className={cn(
                            'type-body font-medium',
                            step.state === 'blocked' && 'text-muted-foreground',
                        )}
                    >
                        {text.title}
                    </p>
                    <p
                        className={cn(
                            'type-small',
                            step.state === 'failed'
                                ? 'text-status-error'
                                : 'text-muted-foreground',
                        )}
                    >
                        {line}
                    </p>
                </div>
                {children}
            </div>
        </li>
    );
}

function ChangeFlow({
    settings,
    change,
}: {
    settings: Settings;
    change: Change;
}) {
    const [dns, certificate, https] = change.steps;
    const ready = change.status === 'ready';

    return (
        <SettingsCard
            title={change.hostname}
            description={
                ready
                    ? 'Everything checks out. Switch when you’re ready.'
                    : 'Setting up. This page updates automatically.'
            }
            actions={<CancelChange hostname={change.hostname} />}
            footer={
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span>
                        {change.checkedAt ? (
                            <>
                                Checked <TimeAgo value={change.checkedAt} />,
                                again every minute.
                            </>
                        ) : (
                            'Checking…'
                        )}
                    </span>
                    <Form {...check.form()} options={{ preserveScroll: true }}>
                        {({ processing }) => (
                            <Button
                                type="submit"
                                variant="outline"
                                size="sm"
                                disabled={processing}
                            >
                                {processing ? <Spinner /> : <RotateCcw />}
                                Check now
                            </Button>
                        )}
                    </Form>
                </div>
            }
        >
            <ol className="divide-y">
                <StepRow step={dns} number={1}>
                    {dns.state !== 'done' && <DnsRecords settings={settings} />}
                </StepRow>
                <StepRow step={certificate} number={2} />
                <StepRow step={https} number={3} />
                <li className="flex gap-4 px-5 py-4">
                    <StepMarker status="todo" number={4} />
                    <div className="flex min-w-0 flex-1 flex-col gap-4 pt-1">
                        <div className="flex flex-col gap-0.5">
                            <p
                                className={cn(
                                    'type-body font-medium',
                                    !ready && 'text-muted-foreground',
                                )}
                            >
                                Switch
                            </p>
                            <p className="type-small text-muted-foreground">
                                {ready
                                    ? 'What changes when you switch:'
                                    : 'After the test passes'}
                            </p>
                        </div>
                        {ready && (
                            <SwitchPlan settings={settings} change={change} />
                        )}
                    </div>
                </li>
            </ol>
        </SettingsCard>
    );
}

function DnsRecords({ settings }: { settings: Settings }) {
    if (settings.records.length === 0) {
        return (
            <p className="type-small text-muted-foreground">
                The dashboard’s server hasn’t reported a public address yet.
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-2 rounded-lg bg-recessed p-3">
            <p className="type-small text-muted-foreground">
                Create{' '}
                {settings.records.length === 1
                    ? 'this record'
                    : 'these records'}{' '}
                at your DNS provider. They point at the dashboard’s server.
            </p>
            <p className="type-small text-muted-foreground">
                Use A records here, not a CNAME to your apps’ domain: that name
                can lead to your other servers, and only the dashboard’s server
                serves the dashboard.
            </p>
            {settings.records.map((record) => (
                <div
                    key={`${record.type}-${record.value}`}
                    className="flex flex-col gap-1.5 sm:flex-row sm:items-center sm:gap-3"
                >
                    <span className="inline-flex h-6 w-14 shrink-0 items-center justify-center rounded border bg-card type-mono-small">
                        {record.type}
                    </span>
                    <CopyValue
                        value={record.name}
                        label="record name"
                        className="flex-1 bg-card"
                    />
                    <CopyValue
                        value={record.value}
                        label="record value"
                        className="flex-1 bg-card"
                    />
                </div>
            ))}
        </div>
    );
}

function PlanRow({
    number,
    title,
    children,
}: {
    number: number;
    title: string;
    children: ReactNode;
}) {
    return (
        <li className="flex gap-3">
            <span className="flex size-5 shrink-0 items-center justify-center rounded-full border type-mono-small text-muted-foreground">
                {number}
            </span>
            <div className="flex flex-col gap-0.5">
                <p className="type-body font-medium">{title}</p>
                <p className="type-small text-muted-foreground">{children}</p>
            </div>
        </li>
    );
}

function SwitchPlan({
    settings,
    change,
}: {
    settings: Settings;
    change: Change;
}) {
    const { impact } = change;
    const apps = settings.githubApps.length;

    return (
        <div className="flex flex-col gap-5">
            <ol className="flex flex-col gap-4 rounded-lg bg-recessed p-4">
                <PlanRow number={1} title="You sign in again">
                    Sign-ins are tied to one address, so everyone signs in again
                    at {change.hostname}.
                </PlanRow>
                <PlanRow
                    number={2}
                    title={
                        impact.keepsPasskeys || impact.passkeysAffected === 0
                            ? 'Passkeys keep working'
                            : `${impact.passkeysAffected} ${impact.passkeysAffected === 1 ? 'passkey stops' : 'passkeys stop'} working`
                    }
                >
                    {impact.keepsPasskeys || impact.passkeysAffected === 0
                        ? 'Nothing to do.'
                        : `Passkeys are tied to ${settings.current.host}. Sign in with your password, then add a new passkey under Settings → Security${impact.yourPasskeysAffected > 0 ? ` (${impact.yourPasskeysAffected} of them are yours)` : ''}.`}
                </PlanRow>
                <PlanRow number={3} title="The old address forwards here">
                    Browsers are redirected to the new address. Servers switch
                    automatically and keep the old address as a fallback.
                </PlanRow>
                {apps > 0 && (
                    <PlanRow
                        number={4}
                        title={`Update ${apps === 1 ? 'your GitHub App' : `${apps} GitHub Apps`}`}
                    >
                        Webhooks keep arriving at the old address for{' '}
                        {settings.transitionDays} days. Set the new URLs on
                        GitHub before then.
                    </PlanRow>
                )}
            </ol>
            <ConfirmSwitch hostname={change.hostname} />
        </div>
    );
}

function ConfirmSwitch({ hostname }: { hostname: string }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button className="self-start">Switch to {hostname}</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Switch to {hostname}?</DialogTitle>
                <DialogDescription>
                    You’ll continue at https://{hostname} and sign in there. You
                    can switch back at any time.
                </DialogDescription>
                <Form {...activate.form()}>
                    {({ processing }) => (
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="ghost" type="button">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                Switch
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function CancelChange({ hostname }: { hostname: string }) {
    const [processing, setProcessing] = useState(false);

    return (
        <Button
            variant="ghost"
            size="sm"
            disabled={processing}
            onClick={() =>
                router.delete(destroy.url(), {
                    preserveScroll: true,
                    onStart: () => setProcessing(true),
                    onFinish: () => setProcessing(false),
                })
            }
            aria-label={`Stop setting up ${hostname}`}
        >
            <Minus />
            Cancel
        </Button>
    );
}

function SwitchBack({ target }: { target: string }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm" className="shrink-0">
                    <RotateCcw />
                    Switch back
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Switch back to {target}?</DialogTitle>
                <DialogDescription>
                    The dashboard moves back to {target} and everyone signs in
                    there again. This domain keeps forwarding to it.
                </DialogDescription>
                <Form {...revert.form()}>
                    {({ processing }) => (
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="ghost" type="button">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                Switch back
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function EarlierAddresses({ settings }: { settings: Settings }) {
    return (
        <SettingsCard
            title="Earlier addresses"
            description="They forward browsers here and keep your servers connected."
        >
            {settings.legacy.map((legacy) => (
                <SettingsRow
                    key={legacy.url}
                    label={
                        <span className="type-mono break-all">
                            {legacy.host}
                        </span>
                    }
                    description={
                        legacy.inTransition
                            ? `The API, CLI, GitHub webhooks and the installer also work here until ${formatDate(legacy.until)}.`
                            : 'Only servers and preview sign-ins still use it.'
                    }
                    align="start"
                >
                    <StatusPill state="idle" label="Forwarding" />
                </SettingsRow>
            ))}
            {settings.meshLoginUrl !== null && (
                <SettingsRow
                    label="Private network"
                    description={
                        <>
                            Servers keep joining through{' '}
                            <span className="type-mono-small">
                                {settings.meshLoginUrl}
                            </span>
                            , because their network clients remember this
                            address.
                        </>
                    }
                />
            )}
        </SettingsCard>
    );
}

function ServerAddresses({ settings }: { settings: Settings }) {
    const moved = settings.servers.filter((server) => server.current).length;

    return (
        <SettingsCard
            title="Servers"
            description={`${moved} of ${settings.servers.length} reach the dashboard at its new address.`}
        >
            {settings.servers.map((server) => {
                const mapped =
                    serverStates[server.state] ?? serverStates.unknown;

                return (
                    <SettingsRow
                        key={server.id}
                        label={server.name}
                        description={
                            server.message ??
                            (server.url ? (
                                <span className="type-mono-small break-all">
                                    {server.url}
                                </span>
                            ) : (
                                'Updates automatically after its next report.'
                            ))
                        }
                        inline
                    >
                        <StatusPill state={mapped.state} label={mapped.label} />
                    </SettingsRow>
                );
            })}
        </SettingsCard>
    );
}

function GitHubApps({ settings }: { settings: Settings }) {
    const urls = settings.githubUrls;

    return (
        <SettingsCard
            title="GitHub Apps"
            description="GitHub doesn’t pick up the new address automatically. Set these URLs in each app’s settings."
            footer={
                <>
                    Or create a new app from Settings → Git, which uses the new
                    address from the start.
                </>
            }
        >
            {settings.githubApps.map((app) => (
                <SettingsRow
                    key={app.appUrl}
                    label={app.name}
                    description={app.team}
                    inline
                >
                    <Button asChild variant="outline" size="sm">
                        <a href={app.appUrl} target="_blank" rel="noreferrer">
                            Open on GitHub
                        </a>
                    </Button>
                </SettingsRow>
            ))}
            <SettingsBody className="grid gap-3">
                <UrlField label="Homepage URL" value={urls.homepage} />
                <UrlField label="Callback URL" value={urls.callback} />
                <UrlField label="Setup URL" value={urls.setup} />
                <UrlField label="Webhook URL" value={urls.webhook} />
            </SettingsBody>
        </SettingsCard>
    );
}

function UrlField({ label, value }: { label: string; value: string }) {
    return (
        <div className="grid gap-1.5 sm:grid-cols-[9rem_1fr] sm:items-center">
            <span className="type-small text-muted-foreground">{label}</span>
            <CopyValue value={value} label={label} />
        </div>
    );
}

DashboardDomain.layout = SettingsLayout;
