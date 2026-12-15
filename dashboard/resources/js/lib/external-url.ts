/**
 * Links that come from outside launchroom (a git server's pull request
 * URL): rendered only when they are http(s), never `javascript:`, `data:`
 * or anything else a browser would run or open in place (FRONTEND-3).
 */
export function httpUrl(url: string | null | undefined): string | null {
    if (typeof url !== 'string' || url.length > 2048) {
        return null;
    }

    try {
        const parsed = new URL(url);

        return parsed.protocol === 'https:' || parsed.protocol === 'http:'
            ? url
            : null;
    } catch {
        return null;
    }
}
