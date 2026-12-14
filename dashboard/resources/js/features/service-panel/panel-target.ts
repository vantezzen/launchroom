/**
 * Which tab the service panel opens on, and the panel drawn on click while
 * its request runs (docs/08 §2, pages/projects/canvas.tsx).
 */

type Node = App.Data.Canvas.CanvasNodeData;
type Panel = App.Data.Canvas.ServicePanelData;
export type Target = {
    tab: App.Enums.ServicePanelTab;
    section: App.Enums.ServiceSettingsSection | null;
};
/** The panel drawn on click while its request runs (docs/08 §2). */
export type Pending = Target & { visit: number; serviceId: string };

/**
 * Which tab a service opens on: the one asked for (the node's hover icons,
 * ⌘K, links), else always Deployments, so a click on a node lands in the
 * same place every time (docs/08 §2). An external service never deploys
 * (D159): it opens on its settings.
 */
export function targetFor(
    explicit?: string,
    kind?: App.Enums.ServiceKind,
): Target {
    // Tab names arrive as strings from links and node icons; the route 404s
    // anything that isn't a tab.
    return {
        tab: (explicit ??
            (kind === 'external'
                ? 'settings'
                : 'deployments')) as App.Enums.ServicePanelTab,
        section: null,
    };
}

/**
 * The panel while its request runs: what the canvas already knows. The
 * open panel of the same service lends its data (switching tabs keeps the
 * header actions); another service waits for its own.
 */
export function placeholderPanel(
    pending: Pending,
    current: Panel | null,
    node: Node,
): Panel {
    const same = current?.serviceId === pending.serviceId ? current : null;
    const settings = pending.tab === 'settings';

    return {
        serviceId: pending.serviceId,
        tab: pending.tab,
        section: settings ? pending.section : null,
        settings: settings ? (same?.settings ?? null) : null,
        canUpdate: same?.canUpdate ?? false,
        canDelete: same?.canDelete ?? false,
        // Team permissions: the same for every service of the project.
        canConsole: current?.canConsole ?? pending.tab === 'console',
        canData:
            node.kind === 'database' &&
            (current?.canData ?? pending.tab === 'data'),
        // The Console's permission; databases have no Commands tab.
        canCommands:
            node.kind !== 'database' &&
            (current?.canConsole ?? pending.tab === 'commands'),
        actionNeeded: same?.actionNeeded ?? 0,
        actionNeededFinding: same?.actionNeededFinding ?? null,
        controls: same?.controls ?? null,
        origin: same?.origin ?? null,
        runtime: same?.runtime ?? null,
        cronRuns: same?.cronRuns ?? [],
        update: same?.update ?? null,
        replicaHint: same?.replicaHint ?? null,
    };
}
