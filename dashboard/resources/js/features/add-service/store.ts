import { useSyncExternalStore } from 'react';

export type AddChoice =
    | 'github'
    | 'catalog'
    | 'image'
    | 'database'
    | 'bucket'
    | 'external'
    | 'worker'
    | 'cron';

/**
 * The add-service sheet's request, shared by the top bar's "+ Add" and the
 * canvas (empty state, context menu) without prop drilling through the
 * persistent layout: where the new node goes and which choice opens first.
 */
type AddServiceRequest = {
    open: boolean;
    position: { x: number; y: number } | null;
    choice: AddChoice | null;
    /** A worker's or cron's parent, picked already (the node menu's Add a cron). */
    parent: string | null;
};

let state: AddServiceRequest = {
    open: false,
    position: null,
    choice: null,
    parent: null,
};
const listeners = new Set<() => void>();

function emit(next: AddServiceRequest): void {
    state = next;
    listeners.forEach((listener) => listener());
}

export function openAddService({
    position = null,
    choice = null,
    parent = null,
}: {
    position?: { x: number; y: number } | null;
    choice?: AddChoice | null;
    parent?: string | null;
} = {}): void {
    emit({ open: true, position, choice, parent });
}

export function closeAddService(): void {
    emit({ ...state, open: false });
}

export function useAddService(): AddServiceRequest {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => state,
        () => state,
    );
}
