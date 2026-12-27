type Growth = App.Data.Servers.DiskGrowthData;

const DAY = 24 * 3600_000;

/** Up to here the graph runs until the disk is full; later than that it shows the direction. */
const FULL_DAYS = 30;

/** Growth that takes longer than a year to fill the disk isn't worth a line. */
const YEAR = 365;

export type Prediction = {
    /** When the disk is full; null when that is more than a month away. */
    fullAt: number | null;
    daysLeft: number;
    /** From the last recorded point, a point a day or closer. */
    points: { t: number; v: number }[];
};

/**
 * Where the growth leads: a straight line at the rate the alert uses, until
 * the disk is full. Null without a day of history and while it doesn't grow.
 */
export function predict(growth: Growth): Prediction | null {
    const first = growth.points[0];
    const last = growth.points[growth.points.length - 1];

    if (!first || !last || growth.perDayMb === null || growth.perDayMb <= 0) {
        return null;
    }

    const daysLeft =
        Math.max(0, growth.totalMb - last.usedMb) / growth.perDayMb;

    if (daysLeft > YEAR) {
        return null;
    }

    const from = Date.parse(last.at);
    const history = (from - Date.parse(first.at)) / DAY;
    const full = daysLeft <= FULL_DAYS;
    const days = full
        ? daysLeft
        : Math.min(FULL_DAYS, Math.max(7, Math.round(history)));
    const steps = Math.max(1, Math.ceil(days), full ? 6 : 1);

    return {
        fullAt: full ? from + daysLeft * DAY : null,
        daysLeft,
        points: Array.from({ length: steps + 1 }, (_, index) => ({
            t: from + (days * DAY * index) / steps,
            v: last.usedMb + (growth.perDayMb! * days * index) / steps,
        })),
    };
}
