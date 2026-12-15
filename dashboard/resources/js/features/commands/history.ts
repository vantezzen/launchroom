/**
 * The command bar's ↑/↓ history (docs/08 §22). One-off commands often carry
 * credentials inline, so the history lives in sessionStorage (gone with the
 * tab), under a key per account, never keeps a command that looks like it
 * holds a secret, and is cleared on Log out (FRONTEND-4).
 */

const PREFIX = 'launchroom.commands.history';
const SIZE = 20;

/** URL user info, `-p<password>`, `--password=…`, `-u user:pass`, `*_TOKEN=…`, bearer or basic auth. */
const SECRET =
    /\/\/[^\s/@:]+:[^\s/@]+@|(?:^|\s)-p\S|--password(?:=|\s)|(?:^|\s)(?:-u|--user)(?:=|\s*)\S*:\S|\b[A-Z0-9_]*(?:TOKEN|SECRET|PASSWORD|PASSWD|API_?KEY|ACCESS_KEY)[A-Z0-9_]*=|\bauthorization\s*:|\bbearer\s+\S/i;

export function looksSecret(command: string): boolean {
    return SECRET.test(command);
}

/** The storage key of $account's history (a short hash, not the address). */
export function historyKey(account: string): string {
    let hash = 0x811c9dc5;

    for (let i = 0; i < account.length; i++) {
        hash ^= account.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193) >>> 0;
    }

    return `${PREFIX}.${hash.toString(36)}`;
}

function store(): Storage | null {
    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

export function readHistory(account: string): string[] {
    try {
        const stored: unknown = JSON.parse(
            store()?.getItem(historyKey(account)) ?? '[]',
        );

        return Array.isArray(stored)
            ? stored.filter((item): item is string => typeof item === 'string')
            : [];
    } catch {
        return [];
    }
}

export function remember(account: string, command: string): void {
    if (looksSecret(command)) {
        return;
    }

    try {
        const next = [
            command,
            ...readHistory(account).filter((item) => item !== command),
        ].slice(0, SIZE);
        store()?.setItem(historyKey(account), JSON.stringify(next));
    } catch {
        // Private mode: ↑ just has nothing to recall.
    }
}

/** Log out: every account's history, and the old browser-wide copy. */
export function clearCommandHistory(): void {
    for (const storage of [store(), localStore()]) {
        try {
            if (!storage) {
                continue;
            }

            const keys = Array.from({ length: storage.length }, (_, i) =>
                storage.key(i),
            ).filter((key): key is string => key?.startsWith(PREFIX) ?? false);
            keys.forEach((key) => storage.removeItem(key));
        } catch {
            // Storage blocked: nothing was kept either.
        }
    }
}

function localStore(): Storage | null {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

/** Earlier versions kept one history per browser in localStorage. */
export function forgetBrowserWideHistory(): void {
    try {
        localStore()?.removeItem(PREFIX);
    } catch {
        // Nothing to forget.
    }
}
