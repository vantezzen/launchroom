import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuShortcut,
} from '@/components/ui/dropdown-menu';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
} from '@/components/ui/popover';
import { LIFECYCLE_CONSEQUENCE } from '@/features/service-lifecycle/lifecycle';
import { PointerMenu } from './pointer-menu';

export type NodeMenuAction =
    | 'open'
    | 'settings'
    | 'variables'
    | 'logs'
    | 'analytics'
    | 'redeploy'
    | 'restart'
    | 'copy-private'
    | 'add-worker'
    | 'add-cron'
    | 'delete';

/**
 * The processes a node can be the parent of from its menu (D152): a
 * worker runs an app's image, a cron an app's or an image service's.
 */
export function processAdds(
    node: Pick<App.Data.Canvas.CanvasNodeData, 'kind' | 'removed'>,
): ('add-worker' | 'add-cron')[] {
    if (node.removed) {
        return [];
    }

    if (node.kind === 'app') {
        return ['add-worker', 'add-cron'];
    }

    return node.kind === 'image' ? ['add-cron'] : [];
}

/**
 * The node menu: right click, Shift+F10 / the context-menu key on a
 * focused node, and the node toolbar's ⋯ all open this one, at the pointer
 * or under the button.
 */
export function NodeContextMenu({
    node,
    position,
    canDeploy,
    canManage,
    onAction,
    onClose,
}: {
    node: App.Data.Canvas.CanvasNodeData;
    position: { x: number; y: number };
    canDeploy: boolean;
    canManage: boolean;
    onAction: (action: NodeMenuAction) => void;
    onClose: () => void;
}) {
    const deployed = node.status.deploymentId !== null && !node.removed;
    const stopped =
        node.status.state === 'idle' && node.status.reason !== 'hibernating';

    return (
        <PointerMenu
            position={position}
            label={`${node.name} actions`}
            onClose={onClose}
        >
            <DropdownMenuItem onSelect={() => onAction('open')}>
                Open
                <DropdownMenuShortcut>Enter</DropdownMenuShortcut>
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAction('logs')}>
                Logs
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAction('analytics')}>
                Analytics
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAction('variables')}>
                Variables
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAction('settings')}>
                Settings
            </DropdownMenuItem>
            {node.privateAddress && (
                <DropdownMenuItem onSelect={() => onAction('copy-private')}>
                    Copy private address
                </DropdownMenuItem>
            )}
            {canManage && processAdds(node).length > 0 && (
                <>
                    <DropdownMenuSeparator />
                    {processAdds(node).map((add) => (
                        <DropdownMenuItem
                            key={add}
                            onSelect={() => onAction(add)}
                        >
                            {add === 'add-worker'
                                ? 'Add a worker…'
                                : 'Add a cron…'}
                        </DropdownMenuItem>
                    ))}
                </>
            )}
            {canDeploy && deployed && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={() => onAction('redeploy')}>
                        Redeploy…
                    </DropdownMenuItem>
                    {!stopped && (
                        <DropdownMenuItem onSelect={() => onAction('restart')}>
                            Restart…
                        </DropdownMenuItem>
                    )}
                </>
            )}
            {canManage && !node.removed && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant="destructive"
                        onSelect={() => onAction('delete')}
                    >
                        Remove from environment
                    </DropdownMenuItem>
                </>
            )}
        </PointerMenu>
    );
}

/**
 * The confirmation after Redeploy or Restart in the node menu
 * (design-system §6: reversible but consequential, so a confirm popover
 * with the consequence), anchored where the menu was.
 */
export function NodeActionConfirm({
    node,
    kind,
    position,
    onConfirm,
    onClose,
}: {
    node: App.Data.Canvas.CanvasNodeData;
    kind: 'redeploy' | 'restart';
    position: { x: number; y: number };
    onConfirm: () => void | Promise<unknown>;
    onClose: () => void;
}) {
    const [busy, setBusy] = useState(false);
    const confirm = async () => {
        setBusy(true);

        try {
            await onConfirm();
        } finally {
            setBusy(false);
            onClose();
        }
    };

    return (
        <Popover open onOpenChange={(open) => !open && onClose()}>
            <PopoverAnchor asChild>
                <span
                    aria-hidden="true"
                    className="pointer-events-none fixed size-px"
                    style={{ left: position.x, top: position.y }}
                />
            </PopoverAnchor>
            <PopoverContent align="start" className="flex w-80 flex-col gap-3">
                <div className="flex flex-col gap-1">
                    <p className="type-label">
                        {kind === 'redeploy'
                            ? `Redeploy ${node.name}?`
                            : `Restart ${node.name}?`}
                    </p>
                    <p className="type-body text-muted-foreground">
                        {LIFECYCLE_CONSEQUENCE[kind]}
                    </p>
                </div>
                <div className="flex justify-end gap-2">
                    <Button variant="ghost" size="sm" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        size="sm"
                        disabled={busy}
                        onClick={() => void confirm()}
                    >
                        {kind === 'redeploy' ? 'Redeploy' : 'Restart'}
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
