import { DiskGrowth } from '@/features/storage/disk-growth';

type Growth = App.Data.Servers.DiskGrowthData;

const GB = 1024;
const DAY = 24 * 3600_000;

/** `used` and `service` in GB by the days before now. */
const growth = (
    days: number,
    used: (before: number) => number,
    service: ((before: number) => number | null) | null,
    patch: Partial<Growth>,
): Growth => {
    const steps = days * (days > 3 ? 4 : 24);

    return {
        disk: 'server-1’s built-in disk',
        totalMb: 240 * GB,
        points: Array.from({ length: steps + 1 }, (_, index) => {
            const before = days - (index * days) / steps;
            const part = service?.(before) ?? null;

            return {
                at: new Date(Date.now() - before * DAY).toISOString(),
                usedMb: Math.round(used(before) * GB),
                serviceMb: part === null ? null : Math.round(part * GB),
            };
        }),
        perDayMb: null,
        service: service ? 'umami-db' : null,
        servicePerDayMb: null,
        serviceGrows: false,
        ...patch,
    };
};

const ballooning = (before: number): number => 24 + 130 * Math.exp(-before / 7);
const wobble = (before: number): number => 2 * Math.sin(before * 2.1);

const STATES: [string, Growth][] = [
    [
        'A database that fills the disk',
        growth(30, (d) => ballooning(d) + 38 + wobble(d), ballooning, {
            perDayMb: 17 * GB,
            servicePerDayMb: 16 * GB,
            serviceGrows: true,
        }),
    ],
    [
        'Sizes recorded since two days ago',
        growth(
            12,
            (d) => 150 - 5 * d,
            (d) => (d < 2 ? 92 - 4 * d : null),
            {
                perDayMb: 5 * GB,
                servicePerDayMb: 4 * GB,
                serviceGrows: true,
            },
        ),
    ],
    [
        'Growth with room for months',
        growth(
            30,
            (d) => 90 - 0.8 * d + wobble(d),
            (d) => 40 - 0.3 * d,
            {
                perDayMb: 0.8 * GB,
                servicePerDayMb: 0.3 * GB,
            },
        ),
    ],
    [
        'A steady disk',
        growth(
            30,
            (d) => 70 + wobble(d),
            () => 31,
            {
                perDayMb: 0,
                servicePerDayMb: 0,
            },
        ),
    ],
    ['The first hours', growth(0.5, (d) => 22 - 3 * d, null, {})],
];

/** D172: how a disk filled up and when it will be full. */
export function DiskGrowthStates() {
    return (
        <div className="grid gap-8 xl:grid-cols-2">
            {STATES.map(([label, state]) => (
                <div key={label} className="flex flex-col gap-3">
                    <span className="type-small text-muted-foreground">
                        {label}
                    </span>
                    <DiskGrowth growth={state} level={3} />
                </div>
            ))}
        </div>
    );
}
