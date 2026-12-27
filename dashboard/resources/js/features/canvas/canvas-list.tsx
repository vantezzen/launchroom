import { ChevronRight, Plus, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { AlertsChip } from '@/components/attention-chip';
import { nodeCue, Status } from '@/components/status';
import { Button } from '@/components/ui/button';
import { GROUPS, groupOf } from './groups';
import { ServiceGlyph } from '@/components/service-glyph';
import { StagedChip } from '@/features/staged-changes/effects';
import { statusDetail } from '@/features/service-status/live-status';
import { FirstDeployStrip } from './first-deploy-strip';
import { brokenReferencesLabel, nodeSignals } from './node-facts';

/**
 * The canvas on phones (design-system §4.3): services as cards grouped
 * Public / Internal / Data, with their open alerts and security updates,
 * broken references and a first deploy's progress; a tap opens the panel full
 * screen. Doubles as the
 * accessible alternative to the canvas.
 */
export function CanvasList({
    nodes,
    header,
    onOpen,
    onAdd,
}: {
    nodes: App.Data.Canvas.CanvasNodeData[];
    onOpen: (serviceId: string) => void;
    /** The phone's way to add (the floating toolbar is desktop only). */
    onAdd?: () => void;
    /** Above the groups, scrolling with them ("Site is live" on phones, D166). */
    header?: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-8 overflow-y-auto px-4 pt-5 pb-24">
            {header}
            {GROUPS.map((group) => {
                const members = nodes.filter(
                    (node) => groupOf(node) === group.id,
                );

                if (members.length === 0) {
                    return null;
                }

                return (
                    <section key={group.id} className="flex flex-col gap-3">
                        <h2 className="flex items-center gap-1.5 type-small text-muted-foreground">
                            <group.icon
                                aria-hidden="true"
                                className="size-3.5"
                            />
                            {group.label}
                        </h2>
                        <ul className="flex flex-col gap-2">
                            {members.map((node) => (
                                <li key={node.id}>
                                    <button
                                        type="button"
                                        onClick={() => onOpen(node.id)}
                                        className="flex min-h-16 w-full items-center gap-3 rounded-[14px] border bg-card p-3.5 text-left shadow-card focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <ServiceGlyph logo={node.logo} />
                                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                            <span className="flex items-center gap-2">
                                                <span className="truncate type-label">
                                                    {node.name}
                                                </span>
                                                {node.staged && (
                                                    <StagedChip
                                                        effect={node.staged}
                                                    />
                                                )}
                                            </span>
                                            <span className="flex min-w-0 items-center gap-2">
                                                <Status
                                                    state={node.status.state}
                                                    cue={nodeCue(node.status)}
                                                    label={node.status.label}
                                                    detail={
                                                        statusDetail(
                                                            node.status,
                                                        ) ?? undefined
                                                    }
                                                    className="min-w-0 type-small"
                                                />
                                                <AlertsChip
                                                    alerts={nodeSignals(node, {
                                                        backupLine: false,
                                                    })}
                                                    size="sm"
                                                    linked={false}
                                                />
                                            </span>
                                            {node.brokenReferences > 0 && (
                                                <span className="inline-flex items-center gap-1.5 type-small text-status-progress">
                                                    <TriangleAlert
                                                        aria-hidden="true"
                                                        className="size-3 shrink-0"
                                                    />
                                                    {brokenReferencesLabel(
                                                        node.brokenReferences,
                                                    )}
                                                </span>
                                            )}
                                            {node.firstDeploy && (
                                                <FirstDeployStrip
                                                    deploy={node.firstDeploy}
                                                    className="mt-1.5"
                                                />
                                            )}
                                        </span>
                                        <ChevronRight
                                            aria-hidden="true"
                                            className="size-4 shrink-0 text-muted-foreground"
                                        />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </section>
                );
            })}
            {onAdd && (
                <Button
                    variant="outline"
                    className="h-11 w-full"
                    onClick={onAdd}
                >
                    <Plus aria-hidden="true" />
                    Add a service
                </Button>
            )}
        </div>
    );
}
