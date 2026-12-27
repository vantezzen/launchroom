import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { useMeasuredWidth } from '@/components/charts/use-measure';
import { StatusIcon } from '@/components/status';
import type { StatusState } from '@/components/status';
import { cn } from '@/lib/utils';
import {
    curveBetween,
    lanePaths,
    layoutTopology,
    pathOf,
    placeLabels,
} from '@/components/topology/layout';
import type { Item } from '@/components/topology/layout';

export type TopologyNode = Item & {
    name: string;
    content: ReactNode;
};

export type LineStyle = {
    /** A CSS colour. */
    stroke: string;
    /** SVG dash pattern; a solid line without. */
    dash?: string;
    opacity?: number;
    /** What it stands for, in the legend. */
    label: string;
};

export type TopologyLine<K extends string> = {
    key: string;
    from: string;
    to: string;
    kind: K;
    /** The whole fact, for the tooltip and screen readers. */
    label: string;
    /** On the line where there is room: the first that fits. */
    texts?: string[];
    /** Icon and colour of the text on the line. */
    state?: StatusState;
};

/** The frame of a node; it fills its box. */
export const nodeFrame = 'h-full w-full rounded-xl border bg-card';

/**
 * Nodes in columns with lines between them, as Server topology and Storage
 * topology draw them. Hovering a node leaves only its lines and neighbours
 * lit. One stacked column when the columns don't fit; there the texts of
 * the lines are in their tooltips, so a node has to say what is wrong itself.
 * A list for screen readers names every line.
 */
export function Topology<K extends string>({
    title,
    columns,
    stack,
    main,
    lines,
    styles,
    details,
    legend = true,
    lanes = false,
    children,
}: {
    title: string;
    columns: TopologyNode[][];
    stack?: TopologyNode[][];
    /** The column the others line up with. */
    main?: number;
    lines: TopologyLine<K>[];
    styles: Record<K, LineStyle>;
    /** Under the drawing, above the legend. */
    details?: ReactNode;
    legend?: boolean;
    /** Stacked, the lines are lanes that several share instead of arcs. */
    lanes?: boolean;
    children?: ReactNode;
}) {
    const id = useId();
    const [ref, width] = useMeasuredWidth<HTMLDivElement>();
    const [hover, setHover] = useState<string | null>(null);

    const nodes = columns.flat();
    const names = new Map(nodes.map((node) => [node.id, node.name]));
    const layout = layoutTopology({
        columns,
        stack,
        main,
        links: lines,
        width,
    });
    const { boxes, height } = layout;
    const paths =
        lanes && !layout.columns ? lanePaths(lines, layout) : undefined;
    const labels = placeLabels(
        lines.map((line) => ({ ...line, icon: line.state !== undefined })),
        layout,
    );
    const lit = (line: { from: string; to: string }) =>
        hover === null || hover === line.from || hover === line.to;
    const between = (line: TopologyLine<K>) =>
        `${names.get(line.from)} – ${names.get(line.to)}: ${line.label}`;
    const kinds = (Object.keys(styles) as K[]).filter((kind) =>
        lines.some((line) => line.kind === kind),
    );

    return (
        <section
            aria-labelledby={id}
            className="flex min-w-0 flex-col gap-6 rounded-xl border bg-card p-6 shadow-card"
        >
            <h2 id={id} className="type-heading">
                {title}
            </h2>

            <div
                ref={ref}
                className="relative w-full"
                style={{ height: height || undefined }}
            >
                {width > 0 && (
                    <>
                        <svg
                            width={width}
                            height={height}
                            aria-hidden="true"
                            className="absolute inset-0 block overflow-visible"
                        >
                            {lines.map((line) => {
                                const a = boxes.get(line.from);
                                const b = boxes.get(line.to);

                                if (!a || !b) {
                                    return null;
                                }

                                return (
                                    <path
                                        key={line.key}
                                        d={
                                            paths?.get(line.key) ??
                                            pathOf(
                                                curveBetween(
                                                    a,
                                                    b,
                                                    layout.columns,
                                                ),
                                            )
                                        }
                                        {...strokeOf(styles[line.kind])}
                                        opacity={
                                            lit(line)
                                                ? (styles[line.kind].opacity ??
                                                  0.85)
                                                : 0.15
                                        }
                                        className="transition-opacity duration-base"
                                    >
                                        <title>{between(line)}</title>
                                    </path>
                                );
                            })}
                        </svg>
                        {labels.map(({ line, box, text }) => (
                            <span
                                key={line.key}
                                aria-hidden="true"
                                title={between(line)}
                                className={cn(
                                    'absolute flex items-center justify-center gap-1 rounded-full border bg-card whitespace-nowrap text-muted-foreground tabular-nums transition-opacity duration-base',
                                    line.state
                                        ? 'type-small'
                                        : 'type-mono-small',
                                    !lit(line) && 'opacity-30',
                                )}
                                style={{
                                    left: box.x,
                                    top: box.y,
                                    width: box.w,
                                    height: box.h,
                                }}
                            >
                                {line.state && (
                                    <StatusIcon
                                        state={line.state}
                                        className="size-3"
                                    />
                                )}
                                {text}
                            </span>
                        ))}
                        {nodes.map((node) => {
                            const box = boxes.get(node.id);
                            const dim =
                                hover !== null &&
                                hover !== node.id &&
                                !lines.some(
                                    (line) =>
                                        lit(line) &&
                                        (line.from === node.id ||
                                            line.to === node.id),
                                );

                            return (
                                box && (
                                    <div
                                        key={node.id}
                                        className={cn(
                                            'absolute transition-opacity duration-base',
                                            dim && 'opacity-45',
                                        )}
                                        style={{
                                            left: box.x,
                                            top: box.y,
                                            width: box.w,
                                            height: box.h,
                                        }}
                                        onPointerEnter={() => setHover(node.id)}
                                        onPointerLeave={() => setHover(null)}
                                    >
                                        {node.content}
                                    </div>
                                )
                            );
                        })}
                    </>
                )}
            </div>

            <ul className="sr-only">
                {lines.map((line) => (
                    <li key={line.key}>
                        {names.get(line.from)} to {names.get(line.to)}:{' '}
                        {line.label}
                    </li>
                ))}
            </ul>

            {details}

            {legend && kinds.length > 0 && (
                <ul
                    aria-label="Legend"
                    className="flex flex-wrap gap-x-5 gap-y-1.5 border-t pt-4 type-small text-muted-foreground"
                >
                    {kinds.map((kind) => (
                        <li
                            key={kind}
                            className="inline-flex items-center gap-2"
                        >
                            <svg
                                width={22}
                                height={4}
                                aria-hidden="true"
                                className="shrink-0"
                            >
                                <path
                                    d="M1 2H21"
                                    {...strokeOf(styles[kind])}
                                    opacity={styles[kind].opacity ?? 0.85}
                                />
                            </svg>
                            {styles[kind].label}
                        </li>
                    ))}
                </ul>
            )}

            {children}
        </section>
    );
}

function strokeOf({ stroke, dash }: LineStyle) {
    return {
        fill: 'none',
        strokeWidth: 1.5,
        strokeLinecap: 'round' as const,
        strokeDasharray: dash,
        style: { stroke },
    };
}
