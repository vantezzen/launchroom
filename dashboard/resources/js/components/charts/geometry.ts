/** Paths, axis ticks and the nearest point, shared by the full-size time charts. */

export type TimePoint = { t: number; v: number | null };

export function nearestIndex(times: number[], t: number): number {
    let best = 0;

    for (let index = 1; index < times.length; index++) {
        if (Math.abs(times[index] - t) < Math.abs(times[best] - t)) {
            best = index;
        }
    }

    return best;
}

export function tickTimes(t0: number, t1: number, count: number): number[] {
    const span = t1 - t0;
    const steps = [
        60_000, 300_000, 900_000, 1_800_000, 3_600_000, 7_200_000, 21_600_000,
        43_200_000, 86_400_000, 172_800_000, 604_800_000,
    ];
    const step =
        steps.find((s) => span / s <= count) ?? steps[steps.length - 1];
    const first = Math.ceil(t0 / step) * step;
    const out: number[] = [];

    for (let t = first; t <= t1; t += step) {
        out.push(t);
    }

    return out;
}

export function lineD(
    points: TimePoint[],
    x: (t: number) => number,
    y: (v: number) => number,
): string {
    let d = '';
    let pen = false;

    for (const point of points) {
        if (point.v === null) {
            pen = false;
            continue;
        }

        d += `${pen ? 'L' : 'M'}${x(point.t).toFixed(1)} ${y(point.v).toFixed(1)}`;
        pen = true;
    }

    return d;
}

export function areaD(
    points: TimePoint[],
    x: (t: number) => number,
    y: (v: number) => number,
    base: number,
): string {
    const runs: { t: number; v: number }[][] = [[]];

    for (const point of points) {
        if (point.v === null) {
            runs.push([]);
        } else {
            runs[runs.length - 1].push({ t: point.t, v: point.v });
        }
    }

    return runs
        .filter((run) => run.length > 1)
        .map(
            (run) =>
                `M${x(run[0].t).toFixed(1)} ${base}` +
                run
                    .map(
                        (point) =>
                            `L${x(point.t).toFixed(1)} ${y(point.v).toFixed(1)}`,
                    )
                    .join('') +
                `L${x(run[run.length - 1].t).toFixed(1)} ${base}Z`,
        )
        .join('');
}
