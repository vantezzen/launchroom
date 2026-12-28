import { parseRepositoryUrl } from './repository-url';

const KEY = 'launchroom.new-project.repository';

/**
 * The repository address that was in the field when somebody left for
 * GitHub, for this tab only. A parsed address, never the typed text: a
 * token in a pasted URL doesn't get here.
 */
export function keepAddress(address: string | null): void {
    try {
        window.sessionStorage.setItem(KEY, address ?? '');
    } catch {
        // Without storage the field is empty on the way back.
    }
}

export function forgetAddress(): void {
    try {
        window.sessionStorage.removeItem(KEY);
    } catch {
        // Nothing was kept.
    }
}

/** null: nobody left for GitHub from this tab. */
export function keptAddress(): string | null {
    try {
        const kept = window.sessionStorage.getItem(KEY);

        return kept === null || kept === ''
            ? kept
            : parseRepositoryUrl(kept).ok
              ? kept
              : '';
    } catch {
        return null;
    }
}
