import { BaseEdge, EdgeLabelRenderer, getBezierPath } from '@xyflow/react';
import { Copy, TriangleAlert } from 'lucide-react';
import type { EdgeProps } from '@xyflow/react';
import { cn } from '@/lib/utils';
import type { ConnectionFlowEdge } from './types';

/** Narrowest a label chip gets, and the room it leaves on each side of the gap. */
const LABEL_MIN_WIDTH = 88;
const LABEL_GAP_MARGIN = 32;

/**
 * "DATABASE_URL", or "DB_* (6)" when a connection injects a family of
 * variables.
 */
function edgeLabel(variables: string[]): string {
    if (variables.length === 0) {
        return '';
    }

    if (variables.length === 1) {
        return variables[0];
    }

    const prefixes = variables.map((key) => key.split('_')[0]);
    const shared = prefixes.every((prefix) => prefix === prefixes[0]);

    return shared
        ? `${prefixes[0]}_* (${variables.length})`
        : `${variables[0]} +${variables.length - 1}`;
}

/**
 * A connection edge with its injected variables as the label (docs/08
 * §3.3). Process links of workers/crons are dotted and unlabelled; the
 * connections a worker or cron gets from its app are dashed and quieter.
 */
export function ConnectionEdge({
    id,
    sourceX,
    sourceY,
    targetX,
    targetY,
    sourcePosition,
    targetPosition,
    markerEnd,
    data,
}: EdgeProps<ConnectionFlowEdge>) {
    const [path, labelX, labelY] = getBezierPath({
        sourceX,
        sourceY,
        targetX,
        targetY,
        sourcePosition,
        targetPosition,
    });

    const inherited = data?.type === 'inherited';
    // The chip stays inside the gap between the two services instead of
    // hiding half under a node (U30); the full names are its tooltip.
    const maxWidth = Math.max(
        LABEL_MIN_WIDTH,
        Math.abs(targetX - sourceX) - LABEL_GAP_MARGIN,
    );
    // A Next.js cache connection (D155) says what it is, not its two variables.
    const label =
        data && (data.type === 'connection' || data.type === 'inherited')
            ? data.style === 'next-cache'
                ? 'Next.js cache'
                : data.absent
                  ? // An external service without values here (D159).
                    'No values here'
                  : edgeLabel(data.variables)
            : null;

    return (
        <>
            <BaseEdge id={id} path={path} markerEnd={markerEnd} />
            {label && data && (
                <EdgeLabelRenderer>
                    <button
                        type="button"
                        className={cn(
                            'nodrag nopan pointer-events-auto absolute flex flex-col items-center rounded-full border bg-card px-2 py-0.5 type-mono-small text-muted-foreground shadow-card',
                            'transition-colors duration-fast hover:border-border-strong hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            inherited &&
                                'bg-background text-muted-foreground/80 shadow-none',
                            data.staged &&
                                'border-dashed border-signal text-signal',
                            data.badge && 'rounded-[10px]',
                            data.badge?.tone === 'danger' &&
                                'border-status-error/50',
                        )}
                        style={{
                            transform: `translate(-50%, -50%) translate(${labelX}px, ${labelY}px)`,
                            maxWidth,
                        }}
                        title={data.variables.join(', ')}
                        aria-label={`${inherited ? 'Connection of its app' : 'Connection'}: ${data.variables.join(', ')}${data.staged ? ' (staged)' : ''}${data.badge ? ` (${data.badge.label})` : ''}`}
                        onClick={(event) => {
                            const rect =
                                event.currentTarget.getBoundingClientRect();
                            data.onOpen?.(data.id, {
                                x: rect.left + rect.width / 2,
                                y: rect.bottom,
                            });
                        }}
                        // Right click opens the same (Shift: the browser's menu).
                        onContextMenu={(event) => {
                            if (event.shiftKey) {
                                return;
                            }

                            event.preventDefault();
                            data.onOpen?.(data.id, {
                                x: event.clientX,
                                y: event.clientY,
                            });
                        }}
                    >
                        <span className="max-w-full truncate">{label}</span>
                        {data.badge && (
                            <span
                                className={cn(
                                    'mt-0.5 flex items-center gap-1 font-sans type-small',
                                    data.badge.tone === 'danger'
                                        ? 'text-status-error'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {data.badge.tone === 'danger' ? (
                                    <TriangleAlert
                                        aria-hidden="true"
                                        className="size-3"
                                    />
                                ) : (
                                    <Copy
                                        aria-hidden="true"
                                        className="size-3"
                                    />
                                )}
                                {data.badge.tone === 'danger'
                                    ? 'shared'
                                    : 'cloned'}
                            </span>
                        )}
                    </button>
                </EdgeLabelRenderer>
            )}
        </>
    );
}
