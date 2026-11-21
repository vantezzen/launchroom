import { toast } from 'sonner';
import {
    holdOptimisticStatus,
    refreshAllLiveStatus,
} from '@/features/service-status/store';
import { requestJson } from '@/lib/http';

type Target = {
    /** The environment's public id (the live-status store's key). */
    environment: string;
    /** The service the status shows on; null for a whole preview. */
    service: string | null;
    name: string;
};

/**
 * Wake now (docs/24 §2.4): the status says "Waking up" at once; the
 * server's next report says how it went. `force` is "Wake anyway" after a
 * wake was refused for memory.
 */
export async function wakeNow(
    url: string,
    target: Target,
    { force = false }: { force?: boolean } = {},
): Promise<boolean> {
    const undo =
        target.service === null
            ? null
            : holdOptimisticStatus(
                  target.environment,
                  target.service,
                  'waking',
              );

    try {
        await requestJson('post', url, { force });
        toast.success(`Waking ${target.name}`);

        return true;
    } catch (error) {
        undo?.();
        toast.error(
            (error as Error).message || `Couldn’t wake ${target.name}.`,
        );

        return false;
    } finally {
        void refreshAllLiveStatus();
    }
}

/** Hibernate now: stops it until the next request. */
export async function hibernateNow(
    url: string,
    target: Target,
): Promise<boolean> {
    try {
        await requestJson('post', url);
        toast.success(`${target.name} hibernates now`);

        return true;
    } catch (error) {
        toast.error(
            (error as Error).message || `Couldn’t hibernate ${target.name}.`,
        );

        return false;
    } finally {
        void refreshAllLiveStatus();
    }
}
