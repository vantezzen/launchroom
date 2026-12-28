import { CalendarClock } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { MetaLine } from '@/components/patterns/meta-line';
import { OptionCards } from '@/components/patterns/option-cards';
import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { relativeTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    CRON_PRESETS,
    describeCron,
    fromBuilder,
    nextRuns,
    normalizeCron,
    parseCron,
    toBuilder,
} from './cron';
import { ScheduleBuilder } from './schedule-builder';
import { browserZone, zoneLabel } from './schedule-value';
import type { ScheduleValue } from './schedule-value';
import { IconTile } from './section';

const FIELD_NAMES = ['minute', 'hour', 'day', 'month', 'weekday'];

/** The schedule a job starts with once "On a schedule" is chosen. */
const DEFAULT_CRON = '0 3 * * *';

/**
 * When a cron job runs, as a choice that is always made: on a schedule or
 * continuously. Controlled and without submit logic, so the Add form, New
 * project's draft and the settings page share it.
 */
export function ScheduleField({
    value,
    onChange,
    error,
    disabled = false,
    timeZone,
    suggested = DEFAULT_CRON,
}: {
    value: ScheduleValue;
    onChange: (value: string | null) => void;
    error?: string;
    disabled?: boolean;
    /** The clock the schedule follows; the viewer's by default. */
    timeZone?: string;
    /** The schedule "On a schedule" starts with. */
    suggested?: string;
}) {
    return (
        <div className="flex flex-col gap-4">
            <ScheduleModeChoice
                value={value}
                disabled={disabled}
                suggested={suggested}
                onChange={onChange}
            />
            {typeof value === 'string' ? (
                <div className="rounded-xl border bg-card p-4">
                    <ScheduleEditor
                        value={value}
                        onChange={onChange}
                        error={error}
                        disabled={disabled}
                        timeZone={timeZone ?? browserZone()}
                    />
                </div>
            ) : (
                <InputError message={error} />
            )}
        </div>
    );
}

/** "On a schedule" or "Runs continuously"; nothing is marked until one is chosen. */
export function ScheduleModeChoice({
    value,
    onChange,
    disabled = false,
    suggested = DEFAULT_CRON,
}: {
    value: ScheduleValue;
    onChange: (value: string | null) => void;
    disabled?: boolean;
    suggested?: string;
}) {
    // Switching to "continuously" and back keeps the schedule.
    const [last, setLast] = useState(suggested);

    return (
        <OptionCards<'schedule' | 'continuous'>
            label="When it runs"
            value={
                value === undefined
                    ? null
                    : value === null
                      ? 'continuous'
                      : 'schedule'
            }
            onChange={(mode) => {
                if (mode === 'continuous') {
                    if (typeof value === 'string') {
                        setLast(value);
                    }

                    onChange(null);
                } else if (typeof value !== 'string') {
                    onChange(value === undefined ? suggested : last);
                }
            }}
            options={[
                {
                    value: 'schedule',
                    title: 'On a schedule',
                    description:
                        'Starts at the times you set. A run that is still going skips the next one.',
                    disabled,
                },
                {
                    value: 'continuous',
                    title: 'Runs continuously',
                    description:
                        'Keeps running and restarts when it exits, like a worker.',
                    disabled,
                },
            ]}
        />
    );
}

/**
 * The schedule in words with its next run, presets, then the schedule as
 * fields (Simple) or as a cron expression (Cron, which opens first for
 * expressions the fields can't show).
 */
export function ScheduleEditor({
    value,
    onChange,
    timeZone,
    error,
    disabled = false,
}: {
    value: string;
    onChange: (cron: string) => void;
    timeZone: string;
    error?: string;
    disabled?: boolean;
}) {
    const inputId = useId();
    const cron = normalizeCron(value);
    const parsed = parseCron(cron);
    const sentence = 'cron' in parsed ? describeCron(parsed.cron) : null;
    const builder = toBuilder(cron);
    const next = useMemo(() => {
        const current = parseCron(cron);

        return 'cron' in current
            ? nextRuns(current.cron, timeZone, 1).at(0)
            : undefined;
    }, [cron, timeZone]);
    const [editor, setEditor] = useState<'simple' | 'cron'>(() =>
        toBuilder(value) ? 'simple' : 'cron',
    );
    const [cronOnly, setCronOnly] = useState(false);
    const shownEditor = editor === 'simple' && builder ? 'simple' : 'cron';

    return (
        <div className="flex flex-col gap-5">
            <div className="flex items-start gap-3" aria-live="polite">
                <IconTile>
                    <CalendarClock />
                </IconTile>
                <div className="flex min-w-0 flex-col gap-0.5">
                    <p className="type-heading">
                        {sentence ?? 'Not a valid schedule'}
                    </p>
                    <p className="type-small text-muted-foreground">
                        {sentence ? (
                            <MetaLine>
                                {zoneLabel(timeZone)}
                                {next
                                    ? `Next run ${relativeTime(next.toISOString())}`
                                    : 'Never matches a date'}
                            </MetaLine>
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
                            disabled={disabled}
                            onClick={() => {
                                onChange(preset.cron);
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

            <div className="flex flex-col gap-4 border-t pt-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    {shownEditor === 'simple' ? (
                        <span className="type-label">Runs</span>
                    ) : (
                        <Label htmlFor={inputId}>Cron expression</Label>
                    )}
                    <TimeRangeSelect<'simple' | 'cron'>
                        label="Edit the schedule as"
                        value={shownEditor}
                        onChange={(mode) => {
                            if (mode === 'simple' && !builder) {
                                setCronOnly(true);

                                return;
                            }

                            setCronOnly(false);
                            setEditor(mode);
                        }}
                        options={[
                            { value: 'simple', label: 'Simple' },
                            { value: 'cron', label: 'Cron' },
                        ]}
                    />
                </div>
                {shownEditor === 'simple' && builder ? (
                    <>
                        <ScheduleBuilder
                            value={builder}
                            timeZone={zoneLabel(timeZone)}
                            disabled={disabled}
                            onChange={(built) => onChange(fromBuilder(built))}
                        />
                        <p className="flex items-center gap-2 type-small text-muted-foreground">
                            As cron
                            <code className="rounded-md bg-hover px-1.5 py-0.5 type-mono-small text-foreground">
                                {cron}
                            </code>
                        </p>
                        <InputError message={error} />
                    </>
                ) : (
                    <div
                        data-setting="schedule-cron"
                        className="flex flex-col gap-3"
                    >
                        {cronOnly && (
                            <p className="type-small text-muted-foreground">
                                This expression only fits the cron field. Pick a
                                preset to start over with fields.
                            </p>
                        )}
                        <div className="flex w-full flex-col gap-1.5 sm:max-w-72">
                            <Input
                                id={inputId}
                                value={value}
                                disabled={disabled}
                                spellCheck={false}
                                autoComplete="off"
                                aria-invalid={'error' in parsed}
                                aria-describedby={`${inputId}-help`}
                                className="font-mono text-[14px] tracking-[0.08em]"
                                onChange={(event) =>
                                    onChange(event.target.value)
                                }
                            />
                            <div
                                aria-hidden="true"
                                className="grid grid-cols-5 gap-1 px-1 text-[11px] leading-4 text-muted-foreground"
                            >
                                {FIELD_NAMES.map((name, index) => (
                                    <span key={name} className="flex flex-col">
                                        <span className="truncate font-mono text-foreground/80">
                                            {cron.split(' ')[index] ?? '–'}
                                        </span>
                                        {name}
                                    </span>
                                ))}
                            </div>
                            <InputError
                                message={
                                    ('error' in parsed
                                        ? parsed.error
                                        : undefined) ?? error
                                }
                            />
                        </div>
                        <p
                            id={`${inputId}-help`}
                            className="type-small text-muted-foreground"
                        >
                            Numbers, *, ranges (1-5), lists (1,15) and steps
                            (*/10), or @hourly, @daily, @weekly, @monthly and
                            @yearly.
                        </p>
                    </div>
                )}
            </div>
        </div>
    );
}
