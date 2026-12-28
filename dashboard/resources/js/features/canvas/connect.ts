type Node = App.Data.Canvas.CanvasNodeData;

/**
 * Whether dragging an edge from one service to another offers a connection.
 * The same kinds ConnectionVariables accepts: workers and crons have no
 * address, an external service has no variables to receive.
 */
export function canConnect(
    from: Node | undefined,
    to: Node | undefined,
    edges: App.Data.Canvas.CanvasEdgeData[],
): boolean {
    return (
        from !== undefined &&
        to !== undefined &&
        from.id !== to.id &&
        !to.removed &&
        from.kind !== 'external' &&
        to.kind !== 'worker' &&
        to.kind !== 'cron' &&
        !edges.some(
            (edge) =>
                edge.type === 'connection' &&
                edge.source === from.id &&
                edge.target === to.id,
        )
    );
}
