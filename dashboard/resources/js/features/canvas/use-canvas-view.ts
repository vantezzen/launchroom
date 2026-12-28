import { useReactFlow } from '@xyflow/react';
import type { Node, OnMove, Viewport } from '@xyflow/react';
import { useCallback, useEffect, useRef } from 'react';
import { NODE_HEIGHT, NODE_WIDTH } from './auto-layout';
import { CANVAS_CARD_WIDTH, useCanvasCardOpen } from './canvas-card';

/** The service panel's width (service-panel.tsx): min(680px, 62%). */
const PANEL_WIDTH = 680;
/** Space around the cards when all of them are shown. */
const PADDING = 0.25;
const MARGIN = 32;
/** Below this zoom the cards can't be read: they use the whole width instead. */
const READABLE_ZOOM = 0.4;

export function prefersReducedMotion(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

function pane(): DOMRect | null {
    return (
        document
            .querySelector<HTMLElement>('.launchroom-canvas')
            ?.getBoundingClientRect() ?? null
    );
}

/** How much of the canvas the open panel covers (nothing on phones, where it is the page). */
function covered(box: DOMRect, panelOpen: boolean): number {
    return panelOpen && window.innerWidth >= 768
        ? Math.min(PANEL_WIDTH, box.width * 0.62) + 12
        : 0;
}

/**
 * What part of the canvas is in view:
 *
 * - it opens with every card in view, once all of them are measured (React
 *   Flow's own `fitView` prop fits before the cards exist);
 * - opening a service moves its card beside the panel, and closing the
 *   panel brings the earlier view back, unless you moved the canvas since;
 * - cards added outside the view (from a template) bring every card into it;
 * - while the first deployment's card is open, all cards fit beside it, until
 *   you move the canvas yourself.
 */
export function useCanvasView(
    nodes: Pick<Node, 'id' | 'measured'>[],
    activeServiceId: string | null,
) {
    const flow = useReactFlow();
    /** The cards the view has accounted for; null until the first fit. */
    const known = useRef<Set<string> | null>(null);
    /** The view to go back to when the panel closes. */
    const before = useRef<Viewport | 'all' | null>(null);
    /** The view this hook chose, `fitting` until it is there; null once you moved it. */
    const automatic = useRef<Viewport | 'fitting' | null>(null);
    const panelOpen = activeServiceId !== null;
    const cardOpen = useCanvasCardOpen();
    const ids = nodes.map((node) => node.id).join(',');
    // Not useNodesInitialized: the group frames never report a size.
    const measured = nodes.every((node) => node.measured?.width !== undefined);

    const showAll = useCallback(
        (duration = 200) => {
            const box = pane();
            let right = box ? covered(box, panelOpen) : 0;

            if (box && right === 0 && cardOpen) {
                const free = box.width - CANVAS_CARD_WIDTH - 2 * MARGIN;
                const { width } = flow.getNodesBounds(flow.getNodes());

                right = free >= width * READABLE_ZOOM ? CANVAS_CARD_WIDTH : 0;
            }

            automatic.current = 'fitting';
            void flow
                .fitView({
                    padding: {
                        top: PADDING,
                        bottom: PADDING,
                        left: right > 0 ? `${MARGIN}px` : PADDING,
                        right: right > 0 ? `${right + MARGIN}px` : PADDING,
                    },
                    maxZoom: 1,
                    duration: prefersReducedMotion() ? 0 : duration,
                })
                .then(() => {
                    if (automatic.current === 'fitting') {
                        automatic.current = flow.getViewport();
                    }
                });
        },
        [flow, panelOpen, cardOpen],
    );

    // The card opened or closed over a view nobody touched.
    const cardWas = useRef(cardOpen);

    useEffect(() => {
        if (cardWas.current === cardOpen || panelOpen) {
            return;
        }

        cardWas.current = cardOpen;

        const view = automatic.current;
        const now = flow.getViewport();
        const untouched =
            view === 'fitting' ||
            // The toolbar's zoom carries no event, so compare.
            (view !== null &&
                view.x === now.x &&
                view.y === now.y &&
                view.zoom === now.zoom);

        if (known.current !== null && untouched) {
            showAll();
        }
    }, [cardOpen, panelOpen, flow, showAll]);

    // Opening, and cards added later.
    useEffect(() => {
        const current = ids === '' ? [] : ids.split(',');
        const box = pane();

        if (!measured || !box || box.width === 0 || current.length === 0) {
            return;
        }

        if (known.current === null) {
            known.current = new Set(current);
            before.current = panelOpen ? 'all' : null;
            showAll(0);

            return;
        }

        const added = current.filter((id) => !known.current?.has(id));
        known.current = new Set(current);

        if (panelOpen || added.length === 0) {
            return;
        }

        const { x, y, zoom } = flow.getViewport();
        const outside = added.some((id) => {
            const node = flow.getNode(id);
            const left = (node?.position.x ?? 0) * zoom + x;
            const top = (node?.position.y ?? 0) * zoom + y;

            return (
                left < 0 ||
                top < 0 ||
                left + (node?.measured?.width ?? NODE_WIDTH) * zoom >
                    box.width ||
                top + (node?.measured?.height ?? NODE_HEIGHT) * zoom >
                    box.height
            );
        });

        if (outside) {
            showAll();
        }
    }, [measured, ids, flow, panelOpen, showAll]);

    // The open service's card beside the panel, and back.
    useEffect(() => {
        if (activeServiceId === null) {
            const view = before.current;
            before.current = null;

            if (view === 'all') {
                showAll();
            } else if (view !== null) {
                void flow.setViewport(view, {
                    duration: prefersReducedMotion() ? 0 : 200,
                });
            }

            return;
        }

        const timer = window.setTimeout(() => {
            const card = document
                .querySelector<HTMLElement>(
                    `.react-flow__node[data-id="${CSS.escape(activeServiceId)}"]`,
                )
                ?.getBoundingClientRect();
            const box = pane();

            if (
                !card ||
                !box ||
                window.innerWidth < 768 ||
                known.current === null
            ) {
                return;
            }

            const right = box.right - covered(box, true) - MARGIN;
            const viewport = flow.getViewport();
            const dx =
                card.right > right || card.left < box.left
                    ? Math.max(box.left + MARGIN, right - card.width) -
                      card.left
                    : 0;
            const dy =
                card.bottom > box.bottom || card.top < box.top
                    ? box.top + (box.height - card.height) / 2 - card.top
                    : 0;

            if (dx !== 0 || dy !== 0) {
                before.current ??= viewport;
                void flow.setViewport(
                    { ...viewport, x: viewport.x + dx, y: viewport.y + dy },
                    { duration: prefersReducedMotion() ? 0 : 200 },
                );
            }
        }, 60);

        return () => window.clearTimeout(timer);
        // showAll changes with the panel, which activeServiceId already says.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeServiceId, flow]);

    // Moved by hand (moves by code carry no event): that view stays.
    const onMoveStart: OnMove = useCallback((event) => {
        if (event) {
            before.current = null;
            automatic.current = null;
        }
    }, []);

    return { showAll, onMoveStart };
}
