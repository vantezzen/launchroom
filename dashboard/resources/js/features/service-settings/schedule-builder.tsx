import { useState } from 'react';
import type { ReactNode } from 'react';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import {
    FREQUENCIES,
    formatTime,
    frequencyOf,
    parseTime,
    withFrequency,
} from './cron';
import type { CronBuilder, Frequency } from './cron';

/** Monday first, as calendars in most places show it; cron counts Sunday as 0. */
const WEEKDAYS = [
    { day: 1, short: 'M', name: 'Monday' },
    { day: 2, short: 'T', name: 'Tuesday' },
    { day: 3, short: 'W', name: 'Wednesday' },
    { day: 4, short: 'T', name: 'Thursday' },
    { day: 5, short: 'F', name: 'Friday' },
    { day: 6, short: 'S', name: 'Saturday' },
    { day: 0, short: 'S', name: 'Sunday' },
];

function clamp(value: string, min: number, max: number, fallback: number) {
    const number = Number.parseInt(value, 10);

    return Number.isNaN(number)
        ? fallback
        : Math.min(max, Math.max(min, number));
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <label className="flex items-center gap-2 type-body">
            <span className="text-muted-foreground">{label}</span>
            {children}
        </label>
    );
}

function NumberInput({
    value,
    min,
    max,
    label,
    disabled,
    onChange,
}: {
    value: number;
    min: number;
    max: number;
    label: string;
    disabled: boolean;
    onChange: (value: number) => void;
}) {
    return (
        <Input
            type="number"
            inputMode="numeric"
            min={min}
            max={max}
            value={value}
            aria-label={label}
            disabled={disabled}
            className="h-9 w-20 tabular-nums"
            onChange={(event) =>
                onChange(clamp(event.target.value, min, max, value))
            }
        />
    );
}

/**
 * The time as 24 h text ("03:30"), like every other time on the page:
 * a native time field shows AM/PM in some browsers (R4 E6).
 */
function TimeInput({
    hour,
    minute,
    timeZone,
    disabled,
    onChange,
}: {
    hour: number;
    minute: number;
    timeZone?: string;
    disabled: boolean;
    onChange: (hour: number, minute: number) => void;
}) {
    const value = formatTime(hour, minute);
    const [text, setText] = useState(value);
    const [shown, setShown] = useState(value);
    const invalid = parseTime(text) === null;

    // Follows the schedule when it changes elsewhere (a preset, Cron).
    if (shown !== value) {
        setShown(value);
        setText(value);
    }

    return (
        <span className="flex items-center gap-2">
            <Input
                value={text}
                inputMode="numeric"
                placeholder="03:30"
                maxLength={5}
                aria-label={timeZone ? `Time in ${timeZone}` : 'Time'}
                aria-invalid={invalid || undefined}
                disabled={disabled}
                className="h-9 w-20 tabular-nums"
                onChange={(event) => {
                    setText(event.target.value);
                    const time = parseTime(event.target.value);

                    if (time) {
                        onChange(time.hour, time.minute);
                    }
                }}
                onBlur={() => setText(value)}
            />
            {timeZone && (
                <span className="type-small text-muted-foreground">
                    {timeZone}
                </span>
            )}
        </span>
    );
}

/**
 * The schedule as fields (Retool, AirOps): how often, then the minute,
 * time, weekdays or day of the month that frequency needs. Writes a cron
 * expression through `fromBuilder`; the page shows it below as a preview.
 */
export function ScheduleBuilder({
    value,
    onChange,
    disabled,
    timeZone,
}: {
    value: CronBuilder;
    onChange: (value: CronBuilder) => void;
    disabled: boolean;
    /** Shown beside the time ("Europe/Berlin"). */
    timeZone?: string;
}) {
    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-3">
                <Select
                    value={frequencyOf(value)}
                    disabled={disabled}
                    onValueChange={(frequency) =>
                        onChange(withFrequency(frequency as Frequency, value))
                    }
                >
                    <SelectTrigger className="h-9 w-48" aria-label="How often">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {FREQUENCIES.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>

                {value.every === 'minutes' && (
                    <Field label="Every">
                        <NumberInput
                            value={value.step}
                            min={1}
                            max={59}
                            label="Minutes between runs"
                            disabled={disabled}
                            onChange={(step) => onChange({ ...value, step })}
                        />
                        <span className="text-muted-foreground">minutes</span>
                    </Field>
                )}

                {value.every === 'hours' && (
                    <>
                        <Field label="Every">
                            <NumberInput
                                value={value.step}
                                min={1}
                                max={23}
                                label="Hours between runs"
                                disabled={disabled}
                                onChange={(step) =>
                                    onChange({ ...value, step })
                                }
                            />
                            <span className="text-muted-foreground">
                                {value.step === 1 ? 'hour' : 'hours'}
                            </span>
                        </Field>
                        <Field label="At minute">
                            <NumberInput
                                value={value.minute}
                                min={0}
                                max={59}
                                label="Minute of the hour"
                                disabled={disabled}
                                onChange={(minute) =>
                                    onChange({ ...value, minute })
                                }
                            />
                        </Field>
                    </>
                )}

                {value.every === 'month' && (
                    <Field label="On day">
                        <NumberInput
                            value={value.day}
                            min={1}
                            max={31}
                            label="Day of the month"
                            disabled={disabled}
                            onChange={(day) => onChange({ ...value, day })}
                        />
                    </Field>
                )}

                {(value.every === 'days' || value.every === 'month') && (
                    <Field label="At">
                        <TimeInput
                            hour={value.hour}
                            minute={value.minute}
                            timeZone={timeZone}
                            disabled={disabled}
                            onChange={(hour, minute) =>
                                onChange({ ...value, hour, minute })
                            }
                        />
                    </Field>
                )}
            </div>

            {value.every === 'days' && (
                <div
                    role="group"
                    aria-label="Weekdays"
                    className="flex flex-wrap items-center gap-1.5"
                >
                    {WEEKDAYS.map(({ day, short, name }) => {
                        const all = value.weekdays.length === 0;
                        const on = all || value.weekdays.includes(day);

                        return (
                            <button
                                key={day}
                                type="button"
                                aria-pressed={on}
                                aria-label={name}
                                title={name}
                                disabled={disabled}
                                onClick={() => {
                                    const current = all
                                        ? WEEKDAYS.map((item) => item.day)
                                        : value.weekdays;
                                    const next = on
                                        ? current.filter((item) => item !== day)
                                        : [...current, day];

                                    // No day left means every day.
                                    onChange({ ...value, weekdays: next });
                                }}
                                className={cn(
                                    'size-8 rounded-full border type-label transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-60',
                                    on
                                        ? 'border-foreground bg-foreground text-background'
                                        : 'bg-card text-muted-foreground hover:border-border-strong hover:text-foreground',
                                )}
                            >
                                {short}
                            </button>
                        );
                    })}
                    <span className="ml-1 type-small text-muted-foreground">
                        {frequencyOf(value) === 'some_days'
                            ? 'Only on the marked days'
                            : null}
                    </span>
                </div>
            )}
        </div>
    );
}
