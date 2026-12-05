import type { Node, NodeProps } from '@xyflow/react';
import { memo } from 'react';
import { cn } from '@/lib/utils';
import { GROUPS } from './groups';
import type { GroupId } from './groups';

type GroupFrameData = { group: GroupId; count: number; framed: boolean };

export type GroupFlowNode = Node<GroupFrameData, 'group-frame'>;

/**
 * A group behind its services (Laravel Cloud environment groups): for two
 * or more services an 18 px frame with a 3 % foreground wash and hairline,
 * label top-left with icon and count; for one service the label alone
 * (U30). Not interactive; it follows the nodes.
 */
export const GroupFrame = memo(function GroupFrame({
    data,
    width,
    height,
}: NodeProps<GroupFlowNode>) {
    const group = GROUPS.find((item) => item.id === data.group);

    if (!group) {
        return null;
    }

    return (
        <div
            aria-hidden="true"
            className={cn(
                'pointer-events-none rounded-[18px]',
                data.framed && 'border border-border bg-foreground/[0.025]',
            )}
            style={{ width, height }}
        >
            <span className="flex items-center gap-1.5 px-4 pt-3 type-small text-muted-foreground">
                <group.icon aria-hidden="true" className="size-3.5" />
                {group.label}
                {data.framed && (
                    <span className="rounded-full bg-(--hover) px-1.5 tabular-nums">
                        {data.count}
                    </span>
                )}
            </span>
        </div>
    );
});
