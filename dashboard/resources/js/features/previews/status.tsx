import { Status, previewStatus } from '@/components/status';
import type { StatusCue, StatusState } from '@/components/status';

/**
 * Status of a pull request's preview (docs/06 §5): its lifecycle, refined by
 * the health of its deployments while it runs.
 */
export function previewState(
    status: App.Enums.Previews.PreviewStatus,
    health: string,
    hibernation: App.Data.Previews.PreviewHibernationData | null = null,
): { state: StatusState; label: string; cue?: StatusCue } {
    if (status !== 'running') {
        return previewStatus[status];
    }

    // Hibernation (docs/24 §13.2): asleep while nobody opens it.
    if (hibernation !== null && health !== 'failed') {
        if (hibernation.state === 'waking') {
            return { state: 'progress', label: 'Waking up' };
        }

        if (
            hibernation.state === 'asleep' ||
            hibernation.state === 'hibernating'
        ) {
            return hibernation.refused
                ? { state: 'warning', label: 'Can’t wake' }
                : { state: 'idle', label: 'Hibernating', cue: 'moon' };
        }
    }

    if (health === 'failed') {
        return { state: 'failed', label: 'Deploy failed' };
    }

    return health === 'live'
        ? { state: 'active', label: 'Live' }
        : { state: 'progress', label: 'Deploying' };
}

export function PreviewStatus({
    status,
    health,
}: {
    status: App.Enums.Previews.PreviewStatus;
    health: string;
}) {
    const { state, label } = previewState(status, health);

    return <Status state={state} label={label} />;
}
