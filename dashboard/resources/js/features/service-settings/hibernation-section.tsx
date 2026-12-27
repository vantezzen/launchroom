import { Link } from '@inertiajs/react';
import { useQueryClient } from '@tanstack/react-query';
import {
    ChevronRight,
    CircleCheck,
    CircleDashed,
    CircleX,
    Info,
    Moon,
    TriangleAlert,
} from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Callout } from '@/components/patterns/callout';
import { LearnMore } from '@/components/patterns/learn-more';
import { OptionCards } from '@/components/patterns/option-cards';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { hibernateNow, wakeNow } from '@/features/hibernation/actions';
import {
    checkRows,
    checksOnce,
    holdDescription,
    idleShort,
    memoryText,
    stateSummary,
    statusLine,
    turnedOnToast,
    unavailable,
    wakesLine,
} from '@/features/hibernation/hibernation';
import type { CheckRow, Unavailable } from '@/features/hibernation/hibernation';
import { HibernationStrip } from '@/features/hibernation/hibernation-strip';
import {
    hibernationQueryKey,
    useServiceHibernation,
} from '@/features/hibernation/use-service-hibernation';
import {
    AwakeThumbnail,
    WaitingThumbnail,
    WakeScreen,
    WakeScreenThumbnail,
} from '@/features/hibernation/wake-screen-preview';
import type { WakeScreenState } from '@/features/hibernation/wake-screen-preview';
import { requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { index as serversRoute } from '@/routes/servers';
import { SettingsPage } from './section';
import type { SettingsContext } from './settings-context';
import type { Navigate } from './settings-tab';

type Data = App.Data.Hibernation.ServiceHibernationData;
type Mode = App.Enums.Hibernation.HibernationMode;

/**
 * Settings → Hibernation (D115, docs/24 §13.1): three modes as cards with
 * a picture of what visitors see, the idle time, what the server reports
 * now with the last 24 hours, and the checks with their reasons and fixes.
 * Changes apply right away (not staged, no deploy). Previews hibernate as
 * a whole: their page shows the preview's setting instead.
 */
export function HibernationSection({
    context,
    navigate,
}: {
    context: SettingsContext;
    navigate: Navigate;
}) {
    const client = useQueryClient();
    const { data } = useServiceHibernation(context.route);
    const [saving, setSaving] = useState(false);
    const name = context.node.name;
    const host = context.node.domain ?? `${context.node.slug}.example.com`;

    const refresh = () =>
        void client.invalidateQueries({
            queryKey: hibernationQueryKey(context.route),
        });

    const save = async (
        body: Partial<App.Data.Hibernation.SetHibernationData>,
        message: string,
    ) => {
        if (!data) {
            return;
        }

        setSaving(true);

        try {
            const next = await requestJson<Data>('patch', data.updateUrl, {
                mode: data.mode,
                idleMinutes: data.idleMinutes,
                ...body,
            });
            client.setQueryData(hibernationQueryKey(context.route), next);
            toast.success(message);
        } catch (error) {
            toast.error((error as Error).message);
        } finally {
            setSaving(false);
        }
    };

    if (!data) {
        return (
            <SettingsPage title="Hibernation" description={intro(name)}>
                <div
                    aria-hidden="true"
                    className="h-56 animate-skeleton-in rounded-xl bg-recessed"
                />
            </SettingsPage>
        );
    }

    return (
        <HibernationSettingsView
            data={data}
            name={name}
            host={host}
            route={context.route}
            saving={saving}
            save={save}
            refresh={refresh}
            navigate={navigate}
        />
    );
}

/**
 * The page itself, from its data: the section above fetches and saves;
 * the design gallery renders it with samples.
 */
export function HibernationSettingsView({
    data,
    name,
    host,
    route,
    saving,
    save,
    refresh,
    navigate,
    whyOpen = false,
}: {
    data: Data;
    name: string;
    host: string;
    route: readonly [string, string, string];
    saving: boolean;
    save: (
        body: Partial<App.Data.Hibernation.SetHibernationData>,
        message: string,
    ) => Promise<void>;
    refresh: () => void;
    navigate: Navigate;
    /** The design gallery shows "Why?" open. */
    whyOpen?: boolean;
}) {
    if (data.preview) {
        return (
            <SettingsPage
                title="Hibernation"
                description="Previews hibernate as a whole while nobody opens them, databases included, and wake on the next visit."
            >
                <PreviewHibernationCard
                    data={data.preview}
                    onChanged={refresh}
                />
            </SettingsPage>
        );
    }

    const eligibility = data.eligibility;

    // Served by the edge from its files (D149): nothing runs, nothing sleeps.
    if (eligibility.general?.code === 'static_site') {
        return (
            <SettingsPage
                title="Hibernation"
                description={eligibility.general.text}
            >
                {null}
            </SettingsPage>
        );
    }

    const on = data.mode !== 'off';
    const setMode = (mode: Mode) => {
        if (saving || mode === data.mode || !data.canManage) {
            return;
        }

        void save(
            { mode },
            mode === 'off'
                ? `Hibernation is off. ${name} stays awake.`
                : on
                  ? mode === 'wake_screen'
                      ? 'Visitors see the wake screen while it wakes'
                      : 'Requests wait while it wakes'
                  : turnedOnToast(name, data.idleMinutes),
        );
    };

    const schedulerOpen =
        eligibility.scheduler !== null && !eligibility.scheduler.acknowledged;
    // Said once (R4 E11): on the cards, with "Why?" for the long reason.
    const why = {
        wake_screen: unavailable(eligibility, 'wake_screen', name),
        hold: unavailable(eligibility, 'hold', name),
    };
    const shown = on ? null : (why.wake_screen ?? why.hold);
    const onCard = (mode: 'wake_screen' | 'hold', description: string) => {
        const reason = why[mode];

        return {
            description:
                reason?.headline ??
                (schedulerOpen
                    ? 'Not available: confirm its scheduled jobs below first.'
                    : description),
            disabled: !data.canManage || reason !== null || schedulerOpen,
        };
    };

    return (
        <SettingsPage title="Hibernation" description={intro(name)}>
            {data.recommendation && data.canManage && (
                <Callout
                    icon={<Moon />}
                    title={data.recommendation.text}
                    actions={
                        <>
                            <Button
                                size="sm"
                                disabled={saving}
                                onClick={() =>
                                    void save(
                                        {
                                            mode: 'wake_screen',
                                            idleMinutes: 30,
                                        },
                                        turnedOnToast(name, 30),
                                    )
                                }
                            >
                                Turn on hibernation
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={async () => {
                                    await requestJson('post', data.dismissUrl);
                                    refresh();
                                }}
                            >
                                Dismiss
                            </Button>
                        </>
                    }
                >
                    It wakes on the next request, so visitors still get the
                    page.
                </Callout>
            )}

            {data.paused && (
                <Callout tone="warning" title="Hibernation is paused">
                    {data.paused} {name} stays awake until this is fixed.
                </Callout>
            )}

            <OptionCards<Mode>
                label="Hibernation"
                value={data.mode}
                onChange={setMode}
                options={[
                    {
                        value: 'off',
                        title: 'Off',
                        description: `${name} runs all the time.`,
                        media: <AwakeThumbnail host={host} />,
                        disabled: !data.canManage,
                    },
                    {
                        value: 'wake_screen',
                        title: 'On, with a wake screen',
                        media: <WakeScreenThumbnail host={host} />,
                        ...onCard(
                            'wake_screen',
                            'Visitors see a short waking-up page, then the app. API clients and bots wait for the app.',
                        ),
                    },
                    {
                        value: 'hold',
                        title: 'On, requests wait',
                        media: <WaitingThumbnail host={host} />,
                        ...onCard(
                            'hold',
                            holdDescription(name, eligibility.startMs),
                        ),
                    },
                ]}
            />

            {shown && (
                <UnavailableWhy
                    reason={shown}
                    navigate={navigate}
                    defaultOpen={whyOpen}
                />
            )}
            {schedulerOpen && eligibility.scheduler && (
                <SchedulerConfirm
                    text={eligibility.scheduler.text}
                    disabled={!data.canManage || saving}
                    onConfirm={() =>
                        void save(
                            { acknowledgeSchedulers: true },
                            'Scheduled jobs confirmed. Hibernation can be turned on.',
                        )
                    }
                />
            )}

            <SettingsCard
                footer={
                    on ? statusLine(data.idleMinutes, data.status) : undefined
                }
            >
                <SettingsRow
                    label="Hibernate after"
                    description="Without a request to its domain. Health checks don’t count."
                    setting="hibernation-idle"
                >
                    <Select
                        value={String(data.idleMinutes)}
                        disabled={!data.canManage || saving}
                        onValueChange={(value) =>
                            void save(
                                { idleMinutes: Number(value) },
                                on
                                    ? `${name} hibernates after ${idleShort(Number(value))} without requests`
                                    : 'Saved',
                            )
                        }
                    >
                        <SelectTrigger
                            className="w-36"
                            aria-label="Hibernate after"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {data.idleOptions.map((minutes) => (
                                <SelectItem
                                    key={minutes}
                                    value={String(minutes)}
                                >
                                    {idleShort(minutes)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </SettingsRow>
                {data.mode !== 'hold' && <WakeScreenRow host={host} />}
            </SettingsCard>

            {data.status && (
                <NowCard
                    data={data}
                    name={name}
                    environment={route[1]}
                    service={route[2]}
                    onChanged={refresh}
                />
            )}

            <ChecksCard
                rows={checksOnce(
                    checkRows(eligibility, data.mode),
                    eligibility,
                    shown,
                )}
                navigate={navigate}
            />
        </SettingsPage>
    );
}

function intro(name: string): ReactNode {
    return (
        <>
            Stop {name} while nobody uses it and start it again on the next
            request. Its memory is free while it hibernates.{' '}
            <LearnMore page="projects/hibernation" />
        </>
    );
}

/**
 * Under the cards when "On" can't be chosen: "Why?" opens the reason in
 * plain words, with its fix beside it. The cards already say the short
 * version, so nothing else on the page repeats it.
 */
function UnavailableWhy({
    reason,
    navigate,
    defaultOpen = false,
}: {
    reason: Unavailable;
    navigate: Navigate;
    defaultOpen?: boolean;
}) {
    const [open, setOpen] = useState(defaultOpen);
    const id = useId();

    return (
        <div className="-mt-2 flex flex-col gap-2 type-small text-muted-foreground">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={id}
                    onClick={() => setOpen((value) => !value)}
                    className="inline-flex items-center gap-1 rounded-sm font-medium text-foreground underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <ChevronRight
                        aria-hidden="true"
                        className={cn(
                            'size-3.5 transition-transform duration-fast',
                            open && 'rotate-90',
                        )}
                    />
                    Why?
                </button>
                {reason.fix && reason.fix !== 'confirm' && (
                    <FixLink fix={reason.fix} navigate={navigate} />
                )}
            </div>
            {open && (
                <p
                    id={id}
                    className="max-w-[65ch] rounded-lg bg-recessed px-3 py-2 break-words"
                >
                    {reason.explanation}
                </p>
            )}
        </div>
    );
}

const FIX_LABEL: Record<App.Enums.Hibernation.HibernationFix, string> = {
    domains: 'Add a domain',
    update_servers: 'Open servers',
    scaling: 'Open scaling',
    canvas: 'Open canvas',
    health_check: 'Open health check',
    confirm: 'Confirm',
};

function FixLink({
    fix,
    navigate,
}: {
    fix: App.Enums.Hibernation.HibernationFix;
    navigate: Navigate;
}) {
    const className =
        'shrink-0 type-small font-medium text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground';

    switch (fix) {
        case 'domains':
            return (
                <button
                    type="button"
                    className={className}
                    onClick={() => navigate('domains')}
                >
                    {FIX_LABEL[fix]}
                </button>
            );
        case 'scaling':
            return (
                <button
                    type="button"
                    className={className}
                    onClick={() => navigate('scaling')}
                >
                    {FIX_LABEL[fix]}
                </button>
            );
        case 'health_check':
            return (
                <button
                    type="button"
                    className={className}
                    onClick={() => navigate('deploy')}
                >
                    {FIX_LABEL[fix]}
                </button>
            );
        case 'update_servers':
            return (
                <Link href={serversRoute().url} className={className}>
                    {FIX_LABEL[fix]}
                </Link>
            );
        case 'canvas':
            return (
                <button
                    type="button"
                    className={className}
                    onClick={() => navigate(null)}
                >
                    {FIX_LABEL[fix]}
                </button>
            );
        default:
            return null;
    }
}

/** "Hibernate anyway, the scheduled jobs can wait" (docs/24 §3.2). */
function SchedulerConfirm({
    text,
    disabled,
    onConfirm,
}: {
    text: string;
    disabled: boolean;
    onConfirm: () => void;
}) {
    return (
        <Callout tone="warning" title="Scheduled jobs inside the app">
            <span>{text}</span>
            <label className="flex items-center gap-2 pt-1 text-foreground">
                <Checkbox
                    disabled={disabled}
                    onCheckedChange={(checked) =>
                        checked === true && onConfirm()
                    }
                />
                Hibernate anyway, the scheduled jobs can wait
            </label>
        </Callout>
    );
}

/** What visitors see: the wake screen, large, in a dialog. */
function WakeScreenRow({ host }: { host: string }) {
    const [open, setOpen] = useState(false);
    const [state, setState] = useState<WakeScreenState>('waking');

    return (
        <SettingsRow
            label="Wake screen"
            description="Shown to browsers that open a page while it wakes. It opens the page automatically, and Back never returns to it."
            setting="hibernation-wake-screen"
        >
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                Preview
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-2xl">
                    <div className="flex flex-col gap-1 border-b px-5 py-4">
                        <DialogTitle>Wake screen</DialogTitle>
                        <DialogDescription>
                            It shows only the address the visitor opened. Bots,
                            API clients and webhooks never see it: they wait for
                            the app.
                        </DialogDescription>
                    </div>
                    <div className="flex gap-1 border-b bg-recessed px-5 py-2">
                        {(
                            [
                                ['waking', 'Waking up'],
                                ['slow', 'After 20 s'],
                                ['refused', 'Short on memory'],
                            ] as const
                        ).map(([value, label]) => (
                            <Button
                                key={value}
                                size="sm"
                                variant={
                                    state === value ? 'secondary' : 'ghost'
                                }
                                aria-pressed={state === value}
                                onClick={() => setState(value)}
                            >
                                {label}
                            </Button>
                        ))}
                    </div>
                    <WakeScreen
                        host={host}
                        state={state}
                        className="min-h-80"
                    />
                </DialogContent>
            </Dialog>
        </SettingsRow>
    );
}

/** What the server reports now, the last 24 hours, Wake now / Hibernate now. */
function NowCard({
    data,
    name,
    environment,
    service,
    onChanged,
}: {
    data: Data;
    name: string;
    environment: string;
    service: string;
    onChanged: () => void;
}) {
    const status = data.status;
    const [busy, setBusy] = useState(false);

    if (!status) {
        return null;
    }

    const summary = stateSummary(status, name);
    const asleep = status.state === 'asleep' || status.state === 'hibernating';
    const target = { environment, service, name };
    const run = async (action: () => Promise<boolean>) => {
        setBusy(true);
        await action();
        setBusy(false);
        onChanged();
    };

    const actions = !data.canOperate ? null : asleep ? (
        <Button
            size="sm"
            variant="outline"
            disabled={busy}
            onClick={() =>
                void run(() =>
                    wakeNow(data.wakeUrl, target, {
                        force: status.refusedNeedMb !== null,
                    }),
                )
            }
        >
            {status.refusedNeedMb !== null ? 'Wake anyway' : 'Wake now'}
        </Button>
    ) : status.state === 'awake' && data.mode !== 'off' ? (
        <Button
            size="sm"
            variant="outline"
            disabled={busy || status.holdText !== null}
            title={status.holdText ?? undefined}
            onClick={() =>
                void run(() => hibernateNow(data.hibernateUrl, target))
            }
        >
            Hibernate now
        </Button>
    ) : null;

    const wakes = wakesLine(status);

    return (
        <SettingsCard title="Now" actions={actions}>
            <div className="flex flex-col gap-4 px-5 py-4">
                <div className="flex min-w-0 flex-col gap-1">
                    <span className="inline-flex items-center gap-1.5 type-body font-medium">
                        <StatusIcon
                            state={summary.tone}
                            cue={summary.moon ? 'moon' : undefined}
                        />
                        {summary.word}
                    </span>
                    <span className="type-small text-muted-foreground">
                        {summary.line}
                    </span>
                </div>
                <HibernationStrip history={status.history} />
                {(wakes || (asleep && status.freedMb > 0)) && (
                    <p className="type-small text-muted-foreground">
                        {[
                            wakes,
                            asleep && status.freedMb > 0
                                ? `Its memory, ${memoryText(status.freedMb)}, is free for other services.`
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' ')}
                    </p>
                )}
            </div>
        </SettingsCard>
    );
}

const CHECK_ICON = {
    ok: CircleCheck,
    blocked: CircleX,
    unknown: CircleDashed,
    warning: TriangleAlert,
    info: Info,
} as const;

const CHECK_TONE = {
    ok: 'text-status-ok',
    blocked: 'text-status-error',
    unknown: 'text-muted-foreground',
    warning: 'text-status-progress',
    info: 'text-muted-foreground',
} as const;

const CHECK_WORD = {
    ok: 'Passes',
    blocked: 'Blocks hibernation',
    unknown: 'Not known yet',
    warning: 'Warning',
    info: 'Note',
} as const;

/** The checks as rows: icon, what was checked, what it found, and its fix. */
function ChecksCard({
    rows,
    navigate,
}: {
    rows: CheckRow[];
    navigate: Navigate;
}) {
    return (
        <SettingsCard
            title="Checks"
            description="What hibernation needs. They run again with every change."
        >
            {rows.map((row) => {
                const Icon = CHECK_ICON[row.state];

                return (
                    <SettingsRow
                        key={row.key}
                        align="start"
                        setting={`hibernation-check-${row.key}`}
                        media={
                            <span
                                className={cn(
                                    'flex size-7 items-center justify-center rounded-lg bg-recessed',
                                    CHECK_TONE[row.state],
                                )}
                            >
                                <Icon aria-hidden="true" className="size-3.5" />
                                <span className="sr-only">
                                    {CHECK_WORD[row.state]}:
                                </span>
                            </span>
                        }
                        label={row.label}
                        description={row.text}
                    >
                        {row.fix && row.fix !== 'confirm' && (
                            <FixLink fix={row.fix} navigate={navigate} />
                        )}
                    </SettingsRow>
                );
            })}
        </SettingsCard>
    );
}

/**
 * A preview's hibernation (docs/24 §2.2, §13.2): the project's setting, its
 * own "Off", why it can't hibernate, and what its server reports. Also on
 * the environment's settings.
 */
export function PreviewHibernationCard({
    data,
    onChanged,
}: {
    data: App.Data.Hibernation.EnvironmentHibernationData;
    onChanged: () => void;
}) {
    const [saving, setSaving] = useState(false);
    const projectWord = data.projectEnabled
        ? `Project default (on, after ${idleShort(data.idleMinutes)})`
        : 'Project default (off)';

    const update = async (off: boolean) => {
        setSaving(true);

        try {
            await requestJson('patch', data.updateUrl, { off });
            toast.success(
                off
                    ? 'This preview stays awake'
                    : 'This preview follows the project’s setting',
            );
            onChanged();
        } catch (error) {
            toast.error((error as Error).message);
        } finally {
            setSaving(false);
        }
    };

    const status = data.status;
    const summary = status ? stateSummary(status, 'this preview') : null;
    const asleep =
        status !== null &&
        (status.state === 'asleep' || status.state === 'hibernating');

    return (
        <SettingsCard
            footer={
                <span>
                    Hibernation of all previews is in{' '}
                    <Link
                        href={data.projectSettingsUrl}
                        className="text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                    >
                        project settings
                    </Link>
                    .
                </span>
            }
        >
            <SettingsRow
                label="Hibernation"
                description={
                    data.reason
                        ? `This preview can’t hibernate: ${data.reason.text}`
                        : 'Stops every service of this preview while nobody opens it.'
                }
                setting="preview-hibernation"
            >
                <Select
                    value={data.off ? 'off' : 'default'}
                    disabled={!data.canManage || saving}
                    onValueChange={(value) => void update(value === 'off')}
                >
                    <SelectTrigger className="w-64" aria-label="Hibernation">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="default">{projectWord}</SelectItem>
                        <SelectItem value="off">Off</SelectItem>
                    </SelectContent>
                </Select>
            </SettingsRow>
            {status && summary && (
                <div className="flex flex-col gap-4 px-5 py-4">
                    <div className="flex items-start justify-between gap-4">
                        <div className="flex min-w-0 flex-col gap-1">
                            <span className="inline-flex items-center gap-1.5 type-body font-medium">
                                <StatusIcon
                                    state={summary.tone}
                                    cue={summary.moon ? 'moon' : undefined}
                                />
                                {summary.word}
                            </span>
                            <span className="type-small text-muted-foreground">
                                {summary.line}
                            </span>
                        </div>
                        {data.canOperate && asleep && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={async () => {
                                    await wakeNow(
                                        data.wakeUrl,
                                        {
                                            environment: '',
                                            service: null,
                                            name: 'this preview',
                                        },
                                        {
                                            force:
                                                status.refusedNeedMb !== null,
                                        },
                                    );
                                    onChanged();
                                }}
                            >
                                {status.refusedNeedMb !== null
                                    ? 'Wake anyway'
                                    : 'Wake now'}
                            </Button>
                        )}
                        {data.canOperate && status.state === 'awake' && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={status.holdText !== null}
                                title={status.holdText ?? undefined}
                                onClick={async () => {
                                    await hibernateNow(data.hibernateUrl, {
                                        environment: '',
                                        service: null,
                                        name: 'This preview',
                                    });
                                    onChanged();
                                }}
                            >
                                Hibernate now
                            </Button>
                        )}
                    </div>
                    <HibernationStrip history={status.history} />
                </div>
            )}
        </SettingsCard>
    );
}
