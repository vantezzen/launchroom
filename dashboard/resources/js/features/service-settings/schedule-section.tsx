import { useForm } from '@inertiajs/react';
import { CalendarClock, Infinity as Continuous } from 'lucide-react';
import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { MetaLine } from '@/components/patterns/meta-line';
import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import services from '@/routes/projects/services';
import {
    CRON_PRESETS,
    describeCron,
    fromBuilder,
    isValidTimeZone,
    nextRuns,
    normalizeCron,
    parseCron,
    toBuilder,
} from './cron';
import { timeoutLabel } from '@/features/commands/format';
import { isCronSecretHeader, requestOf, sendsCronSecret } from './cron-request';
import { RequestCard } from './request-card';
import { RunNowCard } from './run-now-card';
import { ScheduleBuilder } from './schedule-builder';
import { IconTile, SaveRow, SettingsPage } from './section';
import type { SettingsContext } from './settings-context';
import { relativeTime } from '@/lib/format';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';

type Mode = 'schedule' | 'continuous';

/** What a due minute does: start the command, or request a path on the app (D139). */
type Action = 'command' | 'request';

type ScheduleForm = {
    mode: Mode;
    action: Action;
    cron: string;
    timeZone: string;
    /** Seconds, or 'none': stop a run still going after this long (D131). */
    timeout: string;
    method: App.Enums.CronRequestMethod;
    path: string;
    /** Sends Authorization: Bearer ${CRON_SECRET} (Vercel's convention). */
    cronSecret: boolean;
    /** The other fixed headers. */
    headers: App.Data.Services.CronRequestHeader[];
};

/** The timeout choices; a saved value outside them is offered too. */
const TIMEOUTS = [300, 900, 1800, 3600, 7200, 21600, 43200, 86400];

const FIELD_NAMES = ['minute', 'hour', 'day', 'month', 'weekday'];

/** The viewer's zone, as the default for a new schedule. */
function browserZone(): string {
    try {
        const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;

        return zone && isValidTimeZone(zone) ? zone : 'UTC';
    } catch {
        return 'UTC';
    }
}

function zones(current: string): string[] {
    let all: string[] = [];

    try {
        all = (
            Intl as unknown as { supportedValuesOf(key: string): string[] }
        ).supportedValuesOf('timeZone');
    } catch {
        all = [];
    }

    return Array.from(new Set(['UTC', current, ...all]));
}

const zoneLabel = (zone: string) => zone.replace(/_/g, ' ');

function formatRun(date: Date, timeZone: string) {
    return {
        day: new Intl.DateTimeFormat(undefined, {
            timeZone,
            weekday: 'short',
            day: 'numeric',
            month: 'short',
        }).format(date),
        time: new Intl.DateTimeFormat(undefined, {
            timeZone,
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        }).format(date),
    };
}

/**
 * Schedule (cron services): when launchroomd starts the job's command.
 * Presets, then the schedule as fields (Simple) or as a cron expression
 * (Cron, which opens first for expressions the fields can't show), the
 * schedule in words and its next five runs in the chosen time zone.
 * launchroomd keeps the schedule while the dashboard is unreachable; a run
 * still going when the next one is due makes that one skip (docs/04 §1).
 * Run now and the run timeout: D131.
 */
export function ScheduleSection({ context }: { context: SettingsContext }) {
    const { settings, canUpdate } = context;
    const stored = settings.deploy.schedule;
    const storedRequest = stored?.request ?? null;
    const form = useForm<ScheduleForm>({
        mode: stored ? 'schedule' : 'continuous',
        action: storedRequest ? 'request' : 'command',
        cron: stored?.cron ?? '0 3 * * *',
        timeZone: stored?.timeZone ?? browserZone(),
        timeout: stored?.timeoutSeconds
            ? String(stored.timeoutSeconds)
            : 'none',
        method: storedRequest?.method ?? 'GET',
        path: storedRequest?.path ?? '/',
        cronSecret: storedRequest ? sendsCronSecret(storedRequest) : false,
        headers: (storedRequest?.headers ?? []).filter(
            (header) => !isCronSecretHeader(header),
        ),
    });
    const timeoutOptions = Array.from(
        new Set([
            ...TIMEOUTS,
            ...(stored?.timeoutSeconds ? [stored.timeoutSeconds] : []),
        ]),
    ).sort((a, b) => a - b);
    const data = form.data;
    const error = (key: string) =>
        (form.errors as Record<string, string | undefined>)[
            `deploy.schedule.${key}`
        ] ??
        (form.errors as Record<string, string | undefined>)['deploy.schedule'];
    const cron = normalizeCron(data.cron);
    const parsed = parseCron(cron);
    const viewerZone = browserZone();
    const runs = useMemo(() => {
        const current = parseCron(cron);

        return 'cron' in current
            ? nextRuns(current.cron, data.timeZone, 5)
            : [];
    }, [cron, data.timeZone]);
    const sentence = 'cron' in parsed ? describeCron(parsed.cron) : null;
    const builder = toBuilder(cron);
    // Fields first; the cron field for what they can't show.
    const [editor, setEditor] = useState<'simple' | 'cron'>(() =>
        toBuilder(data.cron) ? 'simple' : 'cron',
    );
    const [cronOnly, setCronOnly] = useState(false);
    const shownEditor = editor === 'simple' && builder ? 'simple' : 'cron';
    const zoneOptions = useMemo(() => zones(data.timeZone), [data.timeZone]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (data.mode === 'schedule' && 'error' in parsed) {
            form.setError('cron', parsed.error);

            return;
        }

        form.transform((values) => ({
            deploy: {
                ...settings.deploy,
                schedule:
                    values.mode === 'schedule'
                        ? {
                              cron,
                              timeZone: values.timeZone,
                              timeoutSeconds:
                                  values.timeout === 'none'
                                      ? null
                                      : Number(values.timeout),
                              request:
                                  values.action === 'request'
                                      ? requestOf(values)
                                      : null,
                          }
                        : null,
            },
        }));
        form.patch(services.settings(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <SettingsPage
            title="Schedule"
            description="When this job runs and what it does. Servers keep the schedule even while the dashboard is unreachable."
        >
            <form onSubmit={submit} className="flex flex-col gap-8">
                {stored && (
                    <RunNowCard
                        context={context}
                        timeoutSeconds={stored.timeoutSeconds}
                        request={storedRequest}
                    />
                )}
                <SettingsCard>
                    <SettingsRow
                        setting="schedule-mode"
                        label="Runs"
                        description={
                            data.mode === 'schedule'
                                ? `${data.action === 'request' ? 'Requests the path' : 'Starts the command'} at every matching minute. If a run is still going, the next one is skipped.`
                                : 'Runs the command continuously and restarts it when it exits, like a worker.'
                        }
                    >
                        <TimeRangeSelect<Mode>
                            label="When it runs"
                            value={data.mode}
                            onChange={(mode) => {
                                if (!canUpdate) {
                                    return;
                                }

                                form.setData((current) => ({
                                    ...current,
                                    mode,
                                    // A request needs a schedule.
                                    action:
                                        mode === 'continuous'
                                            ? 'command'
                                            : current.action,
                                }));
                            }}
                            options={[
                                { value: 'schedule', label: 'On a schedule' },
                                { value: 'continuous', label: 'Continuously' },
                            ]}
                        />
                    </SettingsRow>
                    {data.mode === 'schedule' && (
                        <SettingsRow
                            setting="schedule-action"
                            label="Each run"
                            description={
                                data.action === 'request'
                                    ? `Requests a path on ${context.settings.cronApp?.name ?? 'the app'} at its private address, never through the internet. A 2xx answer counts as success.`
                                    : context.settings.cronApp
                                      ? `Starts the command in a new container of the image ${context.settings.cronApp.name} runs.`
                                      : 'Starts the command in a new container of the app’s image.'
                            }
                        >
                            <TimeRangeSelect<Action>
                                label="What each run does"
                                value={data.action}
                                onChange={(action) =>
                                    canUpdate && form.setData('action', action)
                                }
                                options={[
                                    {
                                        value: 'command',
                                        label: 'Run a command',
                                    },
                                    {
                                        value: 'request',
                                        label: 'Request a path',
                                    },
                                ]}
                            />
                        </SettingsRow>
                    )}
                </SettingsCard>

                {data.mode === 'schedule' && data.action === 'request' && (
                    <RequestCard
                        context={context}
                        value={data}
                        onChange={(next) => {
                            form.setData((current) => ({
                                ...current,
                                ...next,
                            }));
                            form.clearErrors();
                        }}
                        error={(key) => error(`request.${key}`)}
                    />
                )}

                {data.mode === 'continuous' ? (
                    <SettingsCard>
                        <SettingsRow
                            media={
                                <IconTile>
                                    <Continuous />
                                </IconTile>
                            }
                            label="No schedule"
                            description="Choose “On a schedule” to run it every few minutes, nightly or weekly."
                        />
                    </SettingsCard>
                ) : (
                    <>
                        <SettingsCard setting="schedule" title="Schedule">
                            <SettingsBody className="flex flex-col gap-5">
                                <div
                                    className="flex items-start gap-3"
                                    aria-live="polite"
                                >
                                    <IconTile>
                                        <CalendarClock />
                                    </IconTile>
                                    <div className="flex min-w-0 flex-col gap-0.5">
                                        <p className="text-[17px] leading-6 font-semibold tracking-[-0.01em]">
                                            {sentence ?? 'Not a valid schedule'}
                                        </p>
                                        <p className="type-small text-muted-foreground">
                                            {sentence ? (
                                                runs.length > 0 ? (
                                                    <MetaLine>
                                                        {zoneLabel(
                                                            data.timeZone,
                                                        )}
                                                        {`Next run ${relativeTime(runs[0].toISOString())}`}
                                                    </MetaLine>
                                                ) : (
                                                    <MetaLine>
                                                        {zoneLabel(
                                                            data.timeZone,
                                                        )}
                                                        Never matches a date
                                                    </MetaLine>
                                                )
                                            ) : (
                                                'Fix the expression below.'
                                            )}
                                        </p>
                                    </div>
                                </div>

                                <div
                                    role="group"
                                    aria-label="Presets"
                                    className="flex flex-wrap gap-2"
                                >
                                    {CRON_PRESETS.map((preset) => {
                                        const selected = preset.cron === cron;

                                        return (
                                            <button
                                                key={preset.cron}
                                                type="button"
                                                aria-pressed={selected}
                                                disabled={!canUpdate}
                                                onClick={() => {
                                                    form.setData(
                                                        'cron',
                                                        preset.cron,
                                                    );
                                                    form.clearErrors('cron');
                                                    setCronOnly(false);
                                                }}
                                                className={cn(
                                                    'h-8 rounded-full border px-3 type-label transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-60',
                                                    selected
                                                        ? 'border-foreground bg-foreground text-background'
                                                        : 'bg-card text-muted-foreground hover:border-border-strong hover:text-foreground',
                                                )}
                                            >
                                                {preset.label}
                                            </button>
                                        );
                                    })}
                                </div>
                            </SettingsBody>

                            <SettingsBody className="flex flex-col gap-4 border-t">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <span className="type-label">
                                        {shownEditor === 'simple'
                                            ? 'Runs'
                                            : 'Cron expression'}
                                    </span>
                                    <TimeRangeSelect<'simple' | 'cron'>
                                        label="Edit the schedule as"
                                        value={shownEditor}
                                        onChange={(next) => {
                                            if (next === 'simple' && !builder) {
                                                setCronOnly(true);

                                                return;
                                            }

                                            setCronOnly(false);
                                            setEditor(next);
                                        }}
                                        options={[
                                            {
                                                value: 'simple',
                                                label: 'Simple',
                                            },
                                            { value: 'cron', label: 'Cron' },
                                        ]}
                                    />
                                </div>
                                {cronOnly && shownEditor === 'cron' && (
                                    <p className="type-small text-muted-foreground">
                                        This expression only fits the cron
                                        field. Pick a preset to start over with
                                        fields.
                                    </p>
                                )}
                                {shownEditor === 'simple' && builder && (
                                    <>
                                        <ScheduleBuilder
                                            value={builder}
                                            timeZone={zoneLabel(data.timeZone)}
                                            disabled={!canUpdate}
                                            onChange={(next) => {
                                                form.setData(
                                                    'cron',
                                                    fromBuilder(next),
                                                );
                                                form.clearErrors('cron');
                                            }}
                                        />
                                        <p className="flex items-center gap-2 type-small text-muted-foreground">
                                            As cron
                                            <code className="rounded-md bg-hover px-1.5 py-0.5 type-mono-small text-foreground">
                                                {cron}
                                            </code>
                                        </p>
                                    </>
                                )}
                            </SettingsBody>

                            {shownEditor === 'cron' && (
                                <SettingsRow
                                    setting="schedule-cron"
                                    label="Cron expression"
                                    description="Minute, hour, day, month and weekday. Numbers, *, ranges (1-5), lists (1,15) and steps (*/10), or @hourly, @daily, @weekly, @monthly and @yearly."
                                    htmlFor="schedule-cron"
                                    align="start"
                                >
                                    <div className="flex w-full flex-col gap-1.5 sm:w-64">
                                        <Input
                                            id="schedule-cron"
                                            value={data.cron}
                                            disabled={!canUpdate}
                                            spellCheck={false}
                                            autoComplete="off"
                                            aria-invalid={'error' in parsed}
                                            className="font-mono text-[14px] tracking-[0.08em]"
                                            onChange={(event) => {
                                                form.setData(
                                                    'cron',
                                                    event.target.value,
                                                );
                                                form.clearErrors('cron');
                                            }}
                                        />
                                        <div
                                            aria-hidden="true"
                                            className="grid grid-cols-5 gap-1 px-1 text-[11px] leading-4 text-muted-foreground"
                                        >
                                            {FIELD_NAMES.map((name, index) => (
                                                <span
                                                    key={name}
                                                    className="flex flex-col"
                                                >
                                                    <span className="truncate font-mono text-foreground/80">
                                                        {cron.split(' ')[
                                                            index
                                                        ] ?? '–'}
                                                    </span>
                                                    {name}
                                                </span>
                                            ))}
                                        </div>
                                        <InputError
                                            message={
                                                ('error' in parsed
                                                    ? parsed.error
                                                    : undefined) ??
                                                form.errors.cron ??
                                                error('cron')
                                            }
                                        />
                                    </div>
                                </SettingsRow>
                            )}

                            <SettingsRow
                                setting="schedule-time-zone"
                                label="Time zone"
                                description="The clock the schedule follows, including daylight saving time."
                            >
                                <div className="flex flex-col gap-1">
                                    <Select
                                        value={data.timeZone}
                                        disabled={!canUpdate}
                                        onValueChange={(zone) =>
                                            form.setData('timeZone', zone)
                                        }
                                    >
                                        <SelectTrigger
                                            className="w-full sm:w-64"
                                            aria-label="Time zone"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent className="max-h-72">
                                            {zoneOptions.map((zone) => (
                                                <SelectItem
                                                    key={zone}
                                                    value={zone}
                                                >
                                                    {zoneLabel(zone)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={error('timeZone')} />
                                </div>
                            </SettingsRow>

                            <SettingsRow
                                setting="schedule-timeout"
                                label="Timeout"
                                description={
                                    data.timeout === 'none'
                                        ? 'A run may take as long as it needs.'
                                        : 'A run still going after this long is stopped and counts as failed. Checked once a minute.'
                                }
                            >
                                <div className="flex flex-col gap-1">
                                    <Select
                                        value={data.timeout}
                                        disabled={!canUpdate}
                                        onValueChange={(timeout) =>
                                            form.setData('timeout', timeout)
                                        }
                                    >
                                        <SelectTrigger
                                            className="w-full sm:w-64"
                                            aria-label="Timeout"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">
                                                No limit
                                            </SelectItem>
                                            {timeoutOptions.map((seconds) => (
                                                <SelectItem
                                                    key={seconds}
                                                    value={String(seconds)}
                                                >
                                                    {`Stop after ${timeoutLabel(seconds)}`}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError
                                        message={error('timeoutSeconds')}
                                    />
                                </div>
                            </SettingsRow>
                        </SettingsCard>

                        <SettingsCard
                            setting="schedule-next-runs"
                            title="Next runs"
                            description={
                                data.timeZone === viewerZone
                                    ? `In ${zoneLabel(data.timeZone)}.`
                                    : `In ${zoneLabel(data.timeZone)}, with your time beside it.`
                            }
                        >
                            {runs.length === 0 ? (
                                <SettingsRow
                                    label={
                                        sentence
                                            ? 'No run in the next five years'
                                            : 'No runs'
                                    }
                                    description={
                                        sentence
                                            ? 'The day and month never meet, such as 30 February.'
                                            : 'Fix the expression to see when it runs.'
                                    }
                                />
                            ) : (
                                <ol className="divide-y">
                                    {runs.map((run, index) => {
                                        const at = formatRun(
                                            run,
                                            data.timeZone,
                                        );
                                        const local = formatRun(
                                            run,
                                            viewerZone,
                                        );

                                        return (
                                            <li
                                                key={run.toISOString()}
                                                className="flex items-center gap-4 px-5 py-3"
                                            >
                                                <span
                                                    aria-hidden="true"
                                                    className={cn(
                                                        'size-2 shrink-0 rounded-full',
                                                        index === 0
                                                            ? 'bg-foreground'
                                                            : 'border border-border-strong',
                                                    )}
                                                />
                                                <span className="w-28 type-body">
                                                    {at.day}
                                                </span>
                                                <span className="type-mono-small tabular-nums">
                                                    {at.time}
                                                </span>
                                                {data.timeZone !==
                                                    viewerZone && (
                                                    <span className="type-small text-muted-foreground tabular-nums">
                                                        {local.day === at.day
                                                            ? local.time
                                                            : `${local.day} ${local.time}`}{' '}
                                                        your time
                                                    </span>
                                                )}
                                                <span className="ml-auto type-small text-muted-foreground">
                                                    {relativeTime(
                                                        run.toISOString(),
                                                    )}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ol>
                            )}
                        </SettingsCard>
                    </>
                )}

                {canUpdate && (
                    <SaveRow
                        dirty={form.isDirty}
                        processing={form.processing}
                        onReset={() => {
                            form.reset();
                            form.clearErrors();
                        }}
                        stages="restart"
                        fields={form.data}
                        labels={{
                            mode: ['Schedule', 'schedule-mode'],
                            action: ['Each run', 'schedule-action'],
                            method: ['Path', 'schedule-request-path'],
                            path: ['Path', 'schedule-request-path'],
                            cronSecret: [
                                'CRON_SECRET',
                                'schedule-request-secret',
                            ],
                            headers: ['Headers', 'schedule-request-headers'],
                            cron: ['Schedule', 'schedule'],
                            timeZone: ['Time zone', 'schedule-time-zone'],
                            timeout: ['Timeout', 'schedule-timeout'],
                        }}
                    />
                )}
            </form>
        </SettingsPage>
    );
}
