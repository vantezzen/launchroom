import { Link, router } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { Button } from '@/components/ui/button';
import {
    optimisticQueued,
    rollbackToast,
} from '@/features/service-lifecycle/optimistic';
import { undo as undoChange } from '@/routes/deployments';
import { settingHref } from './setting-link';

type Detail = App.Data.Deployments.DeploymentDetailData;
type Undo = App.Data.Deployments.SettingsUndoData;

/** `?undo=1` opens the confirmation (the "needs attention" popover links there). */
export const UNDO_PARAM = 'undo';

function undoLabel(undo: Undo): string {
    return undo.items.length === 1 ? 'Undo this change' : 'Undo these changes';
}

/** What changed since the version that is still live, each with a link to its setting. */
export function ChangedSettings({
    detail,
    undo,
}: {
    detail: Detail;
    undo: Undo;
}) {
    const { projectId, environmentId, serviceId } = detail.deployment;

    return (
        <div className="flex min-w-0 flex-col gap-1 type-small">
            <p className="text-muted-foreground">
                Changed since the live version
            </p>
            <ul className="flex min-w-0 flex-wrap gap-x-4 gap-y-1">
                {undo.items.map((item) => (
                    <li key={item.path} className="min-w-0">
                        <Link
                            href={settingHref(
                                {
                                    project: projectId,
                                    environment: environmentId,
                                    service: serviceId,
                                },
                                item.path,
                            )}
                            className="[overflow-wrap:anywhere] underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                        >
                            {item.label}
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * "Undo this change" on a deployment that failed after a settings change
 * (D176): the live version's settings come back and are deployed, or join
 * the changes that are already staged.
 */
export function UndoChangeButton({
    detail,
    undo,
    primary,
}: {
    detail: Detail;
    undo: Undo;
    primary: boolean;
}) {
    const [open, setOpen] = useState(
        () =>
            new URLSearchParams(window.location.search).get(UNDO_PARAM) === '1',
    );
    const { projectId, environmentId, serviceId, id } = detail.deployment;
    const label = undoLabel(undo);

    return (
        <ConfirmPopover
            open={open}
            onOpenChange={setOpen}
            align="start"
            title={`${label}?`}
            body={
                <ul className="flex flex-col gap-1 type-small">
                    {undo.items.map((item) => (
                        <li
                            key={item.path}
                            className="[overflow-wrap:anywhere]"
                        >
                            {item.label}
                        </li>
                    ))}
                </ul>
            }
            consequence={
                <>
                    {undo.stagesOnly
                        ? 'The settings of the live version are staged. Other changes are staged too, so you review and apply them together.'
                        : 'The settings of the live version come back and are deployed.'}
                    {undo.changesOtherEnvironments &&
                        ' The source is shared: other environments get it as a staged change.'}
                    {undo.kept.map((sentence) => (
                        <span key={sentence} className="mt-2 block">
                            {sentence}
                        </span>
                    ))}
                </>
            }
            confirmLabel={undo.stagesOnly ? 'Stage undo' : 'Undo and deploy'}
            onConfirm={() =>
                router.post(
                    undoChange({
                        project: projectId,
                        environment: environmentId,
                        deployment: id,
                    }).url,
                    {},
                    {
                        preserveScroll: true,
                        ...(undo.stagesOnly
                            ? {}
                            : { optimistic: optimisticQueued(serviceId) }),
                        ...rollbackToast('Couldn’t undo the change.'),
                    },
                )
            }
        >
            <Button
                size="sm"
                variant={primary ? 'default' : 'outline'}
                onClick={() => setOpen(true)}
            >
                <Undo2 aria-hidden="true" />
                {label}
            </Button>
        </ConfirmPopover>
    );
}
