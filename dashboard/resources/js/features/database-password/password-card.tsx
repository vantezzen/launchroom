import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { ServiceActivityEvents } from '@/components/channel-events';
import { requestJson } from '@/lib/http';
import {
    continueMethod as continueRoute,
    show as showRoute,
    store as storeRoute,
} from '@/routes/transfers/services/password';
import { PasswordDialog } from './password-dialog';
import { isWorking, PasswordView } from './password-view';
import type { DatabasePassword } from './password-view';

/**
 * Changing a managed database's password on its Source settings (D180,
 * docs/14 §20). Hidden from people who may not change it.
 */
export function PasswordCard({
    serviceInstanceId,
    environment,
    service,
}: {
    serviceInstanceId: string;
    environment: string;
    service: string;
}) {
    const queryClient = useQueryClient();
    const key = useMemo(
        () => ['database-password', serviceInstanceId] as const,
        [serviceInstanceId],
    );
    const query = useQuery({
        queryKey: key,
        queryFn: ({ signal }) =>
            requestJson<DatabasePassword>(
                'get',
                showRoute(serviceInstanceId).url,
                undefined,
                signal,
            ),
        refetchInterval: (current) =>
            isWorking(current.state.data?.run ?? null) ? 3000 : false,
        retry: false,
    });
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const data = query.data ?? null;
    const changing = isWorking(data?.run ?? null);

    // The Version card next to this one is locked while a change runs.
    useEffect(() => {
        void queryClient.invalidateQueries({
            queryKey: ['database-upgrade', serviceInstanceId],
        });
    }, [changing, queryClient, serviceInstanceId]);

    if (data === null) {
        return null;
    }

    const post = async (url: string, body?: unknown) => {
        setBusy(true);
        setError(null);

        try {
            queryClient.setQueryData(
                key,
                await requestJson<DatabasePassword>('post', url, body),
            );
            setConfirming(false);
        } catch (failure) {
            const message =
                failure instanceof Error
                    ? failure.message
                    : 'That didn’t work.';

            if (confirming) {
                setError(message);
            } else {
                toast.error(message);
            }

            void queryClient.invalidateQueries({ queryKey: key });
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <ServiceActivityEvents
                environment={environment}
                service={service}
                topic="passwords"
                onChange={() =>
                    void queryClient.invalidateQueries({ queryKey: key })
                }
            />
            <PasswordView
                data={data}
                busy={busy}
                onChange={() => {
                    setError(null);
                    setConfirming(true);
                    // What restarts may have changed since the page opened.
                    void query.refetch();
                }}
                onContinue={(putBack) =>
                    void post(continueRoute(serviceInstanceId).url, { putBack })
                }
            />
            <PasswordDialog
                open={confirming}
                onOpenChange={setConfirming}
                data={data}
                busy={busy}
                error={error}
                onConfirm={() => void post(storeRoute(serviceInstanceId).url)}
            />
        </>
    );
}
