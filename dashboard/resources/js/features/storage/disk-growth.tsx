import { useQuery } from '@tanstack/react-query';
import { CapacityChart } from '@/components/charts/capacity-chart';
import { Section } from '@/components/patterns/section';
import { formatBytes } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { diskGrowth } from '@/routes/services';
import { predict } from './growth';
import type { Prediction } from './growth';

type Growth = App.Data.Servers.DiskGrowthData;

const mb = (value: number): string => formatBytes(value * 1024 * 1024);

const day = (ms: number): string =>
    new Date(ms).toLocaleDateString('en-GB', { day: 'numeric', month: 'long' });

/** How a disk filled up and when it will be full (D172). Nothing until there is a history. */
export function DiskGrowth({
    growth,
    level,
}: {
    /** Undefined until the deferred prop is there. */
    growth?: Growth | null;
    level?: 2 | 3 | 4;
}) {
    if (!growth) {
        return null;
    }

    const prediction = predict(growth);
    const { service } = growth;

    return (
        <Section title="Growth" level={level}>
            <div className="flex flex-col gap-5 rounded-xl border bg-card p-5 shadow-card">
                <p className="type-body text-pretty text-muted-foreground">
                    {words(growth, prediction)}
                </p>
                <CapacityChart
                    title={`Space used on ${growth.disk}`}
                    capacity={growth.totalMb}
                    used={growth.points.map((point) => ({
                        t: Date.parse(point.at),
                        v: point.usedMb,
                    }))}
                    part={
                        service === null
                            ? undefined
                            : {
                                  label: service,
                                  points: growth.points.map((point) => ({
                                      t: Date.parse(point.at),
                                      v: point.serviceMb,
                                  })),
                              }
                    }
                    prediction={prediction?.points}
                    fullLabel={
                        prediction?.fullAt
                            ? `Full around ${day(prediction.fullAt)}`
                            : undefined
                    }
                    formatValue={mb}
                />
            </div>
        </Section>
    );
}

function words(growth: Growth, prediction: Prediction | null): string {
    if (growth.perDayMb === null) {
        return 'The prediction needs a full day of recent reports from the server.';
    }

    if (prediction === null) {
        return `${growth.disk} isn’t filling up at the moment.`;
    }

    const who =
        growth.serviceGrows && growth.service && growth.servicePerDayMb
            ? `${growth.service} grows by about ${mb(growth.servicePerDayMb)} a day, and everything on ${growth.disk} together by ${mb(growth.perDayMb)}.`
            : `${growth.disk} fills up by about ${mb(growth.perDayMb)} a day.`;

    return prediction.fullAt === null
        ? `${who} At this rate it has room for more than a month.`
        : `${who} At this rate the disk is full around ${day(prediction.fullAt)}.`;
}

/** For a service's Volumes settings: asked for when the page opens. */
export function ServiceDiskGrowth({ instanceId }: { instanceId: string }) {
    const { data } = useQuery({
        queryKey: ['disk-growth', instanceId],
        queryFn: ({ signal }) =>
            requestJson<{ growth: Growth | null }>(
                'get',
                diskGrowth(instanceId).url,
                undefined,
                signal,
            ),
        staleTime: 60_000,
        retry: false,
    });

    return <DiskGrowth growth={data?.growth} level={4} />;
}
