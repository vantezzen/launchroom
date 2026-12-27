import { MetaLine } from '@/components/patterns/meta-line';
import { Section } from '@/components/patterns/section';
import { Status } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { retiredState, until } from '@/features/servers/retired-volumes';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import { freeOf, fullIn, SPEED, usedPercent } from './format';
import type { Speed } from './format';
import { SpaceBar } from './space-bar';

/*
| What the page of a storage and the page of a server's built-in disk share.
*/

/** The picture of a disk and how full it is. */
export function SpacePanel({
    picture,
    failed = false,
    status,
    space,
    services,
    copies,
    old = false,
}: {
    picture: React.ReactNode;
    failed?: boolean;
    status: React.ReactNode;
    space: {
        totalBytes: number | null;
        freeBytes: number | null;
        forecast: App.Data.Servers.DiskForecastData | null;
    };
    services: number;
    copies: number;
    /** The numbers are from when it was last connected. */
    old?: boolean;
}) {
    const { totalBytes, freeBytes, forecast } = space;
    const percent = usedPercent(totalBytes, freeBytes);

    return (
        <section
            aria-label="Space"
            className="grid overflow-hidden rounded-[14px] border bg-card shadow-card md:grid-cols-[300px_minmax(0,1fr)]"
        >
            <div
                className={cn(
                    'flex items-center justify-center border-b bg-recessed py-3 md:border-r md:border-b-0',
                    failed && 'bg-status-error-soft/40',
                )}
            >
                {picture}
            </div>
            <div className="flex min-w-0 flex-col justify-center gap-5 p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-1">
                        <span className="type-stat tabular-nums">
                            {percent === null
                                ? 'Not measured'
                                : `${Math.round(percent)}% used`}
                        </span>
                        <span className="type-body text-muted-foreground tabular-nums">
                            {percent === null
                                ? 'The server reports its size within a few minutes.'
                                : freeOf(freeBytes, totalBytes)}
                            {percent !== null &&
                                old &&
                                ' when it was last connected'}
                        </span>
                    </div>
                    {status}
                </div>
                <SpaceBar
                    total={totalBytes}
                    free={freeBytes}
                    services={services}
                    copies={copies}
                    legend
                />
                {forecast && (
                    <p className="type-small text-status-progress">
                        {fullIn(forecast.daysLeft)} if it keeps growing by{' '}
                        {formatBytes(forecast.perDayMb * 1024 * 1024)} a day.
                    </p>
                )}
            </div>
        </section>
    );
}

export function SpeedSection({
    speed,
    testing,
    failed,
    canTest,
    several = false,
}: {
    speed: Speed | null;
    testing: boolean;
    /** The last test didn’t finish. */
    failed: boolean;
    canTest: boolean;
    /** More than one server uses it, so it says which one tested. */
    several?: boolean;
}) {
    const rating = speed?.rating ?? null;
    const facts = speed
        ? [
              ['Writing', speed.writeMbps, 'MB/s'],
              ['Reading', speed.readMbps, 'MB/s'],
              ['Small reads', speed.readIops, 'per second'],
          ]
        : [];

    return (
        <Section title="Speed">
            <div className="flex flex-col gap-5 rounded-xl border bg-card p-5 shadow-card">
                <div className="flex flex-col gap-2.5">
                    <div aria-hidden="true" className="grid grid-cols-3 gap-1">
                        {(['slow', 'fine', 'fast'] as const).map((step) => (
                            <span key={step} className="flex flex-col gap-1.5">
                                <span
                                    className={cn(
                                        'h-1.5 rounded-full',
                                        rating !== null &&
                                            SPEED[step].step <=
                                                SPEED[rating].step
                                            ? 'bg-foreground'
                                            : 'bg-border',
                                    )}
                                />
                                <span
                                    className={cn(
                                        'type-small',
                                        step === rating
                                            ? 'font-medium text-foreground'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {SPEED[step].label}
                                </span>
                            </span>
                        ))}
                    </div>
                    <p className="type-body text-muted-foreground">
                        {rating ? (
                            <>
                                <span className="sr-only">
                                    {SPEED[rating].label}.{' '}
                                </span>
                                {SPEED[rating].detail}
                            </>
                        ) : testing ? (
                            'Testing now.'
                        ) : !canTest ? (
                            'Not tested yet.'
                        ) : (
                            'Not tested yet. Test speed measures how fast it reads and writes.'
                        )}
                    </p>
                    {failed && !testing && (
                        <p className="type-small text-status-progress">
                            The last test didn’t finish. Try again in a moment.
                        </p>
                    )}
                </div>
                {speed && (
                    <dl className="flex flex-col gap-2 border-t pt-4 type-body">
                        {facts.map(
                            ([name, value, unit]) =>
                                value !== null && (
                                    <Fact key={name} label={String(name)}>
                                        {Number(value).toLocaleString('en')}{' '}
                                        {unit}
                                    </Fact>
                                ),
                        )}
                        {speed.fsyncMs !== null && (
                            <Fact label="Saved writes">
                                {speed.fsyncMs.toLocaleString('en', {
                                    maximumFractionDigits: 1,
                                })}{' '}
                                ms
                            </Fact>
                        )}
                        {speed.testedAt && (
                            <Fact label="Tested">
                                <span>
                                    <TimeAgo value={speed.testedAt} />
                                    {several &&
                                        speed.server &&
                                        ` from ${speed.server}`}
                                </span>
                            </Fact>
                        )}
                    </dl>
                )}
            </div>
        </Section>
    );
}

/** Kept until its retention ends; one a server refuses to delete says why. */
export function RetiredData({
    volumes,
}: {
    volumes: App.Data.Servers.RetiredVolumeData[];
}) {
    return (
        <ul className="divide-y rounded-xl border bg-card shadow-card">
            {volumes.map((volume) => {
                const { state, label } = retiredState(volume);

                return (
                    <li
                        key={volume.id}
                        className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-3.5"
                    >
                        <span className="flex min-w-0 flex-col">
                            <span className="type-body font-medium">
                                {volume.label}
                            </span>
                            <MetaLine className="type-small text-muted-foreground">
                                {volume.name}
                                {volume.server}
                                {volume.status === 'retained' &&
                                    !volume.needsConfirmation &&
                                    until(volume.retainUntil)}
                            </MetaLine>
                            {volume.message && (
                                <span className="type-small break-words text-status-progress">
                                    {volume.server} couldn’t delete it:{' '}
                                    {volume.message}
                                </span>
                            )}
                        </span>
                        <Status
                            state={state}
                            label={label}
                            className="shrink-0 type-small"
                        />
                    </li>
                );
            })}
        </ul>
    );
}

/** One row of a list of facts (`dl`). */
export function Fact({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <dt className="shrink-0 text-muted-foreground">{label}</dt>
            <dd className="min-w-0 text-right [overflow-wrap:anywhere] tabular-nums">
                {children}
            </dd>
        </div>
    );
}
