import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Callout } from '@/components/patterns/callout';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { requestJson } from '@/lib/http';
import {
    cancel as cancelRoute,
    show as showRoute,
    store as storeRoute,
} from '@/routes/transfers/services/maintenance';
import { MaintenanceView } from './maintenance-view';
import { SettingsPage, useSettingsPage } from './section';
import type { SettingsContext } from './settings-context';

type Maintenance = App.Data.Databases.DatabaseMaintenanceData;

/** Numbers older than this are measured again when the page opens. */
const STALE_MS = 10 * 60_000;

/**
 * Settings → Maintenance of a managed Postgres (D169, docs/08 §16.1).
 * Opening it measures the tables unless that happened minutes ago; a
 * sleeping database is only woken on request.
 */
export function MaintenanceSection({ context }: { context: SettingsContext }) {
    const id = context.settings.advanced.instanceId;
    const { active } = useSettingsPage();
    const queryClient = useQueryClient();
    const key = useMemo(() => ['database-maintenance', id] as const, [id]);
    const query = useQuery({
        queryKey: key,
        queryFn: ({ signal }) =>
            requestJson<Maintenance>(
                'get',
                showRoute(id).url,
                undefined,
                signal,
            ),
        refetchInterval: (current) => {
            const data = current.state.data;

            return data &&
                (data.measuring ||
                    data.run?.status === 'pending' ||
                    data.run?.status === 'leased')
                ? 2000
                : false;
        },
        retry: false,
    });
    const [busy, setBusy] = useState(false);
    const measuredOnce = useRef(false);
    const data = query.data ?? null;

    const post = async (url: string, body: unknown, done?: string) => {
        setBusy(true);

        try {
            queryClient.setQueryData(
                key,
                await requestJson<Maintenance>('post', url, body),
            );

            if (done) {
                toast.success(done);
            }
        } catch (error) {
            toast.error(
                error instanceof Error ? error.message : 'That didn’t work.',
            );
            void queryClient.invalidateQueries({ queryKey: key });
        } finally {
            setBusy(false);
        }
    };
    const measure = () => post(storeRoute(id).url, { action: 'inspect' });

    useEffect(() => {
        if (!active || data === null || measuredOnce.current) {
            return;
        }

        measuredOnce.current = true;

        const stale =
            data.measuredAt === null ||
            Date.now() - new Date(data.measuredAt).getTime() > STALE_MS;
        const working =
            data.run?.status === 'pending' || data.run?.status === 'leased';

        if (
            stale &&
            data.awake &&
            !data.measuring &&
            !working &&
            data.unavailable === null
        ) {
            void measure();
        }
        // Only the first answer decides; later ones are the user's clicks.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [active, data]);

    return (
        <SettingsPage
            title="Maintenance"
            description="Disk usage and cleanup of this database."
        >
            {data !== null ? (
                <MaintenanceView
                    data={data}
                    busy={busy}
                    onMeasure={() => void measure()}
                    onCleanUp={() =>
                        void post(
                            storeRoute(id).url,
                            { action: 'vacuum' },
                            'Cleaning up',
                        )
                    }
                    onGiveBack={(table) =>
                        post(
                            storeRoute(id).url,
                            {
                                action: 'vacuum_full',
                                schema: table.schema,
                                table: table.name,
                            },
                            `Rewriting ${table.name}`,
                        )
                    }
                    onCancel={() => void post(cancelRoute(id).url, undefined)}
                />
            ) : query.isError ? (
                <Callout
                    tone="error"
                    title="This page couldn’t load"
                    actions={
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => void query.refetch()}
                        >
                            Retry
                        </Button>
                    }
                >
                    {query.error.message}
                </Callout>
            ) : (
                <Skeleton className="h-40 w-full rounded-xl" />
            )}
        </SettingsPage>
    );
}
