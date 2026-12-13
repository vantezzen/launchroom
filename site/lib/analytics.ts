/**
 * Privacy-friendly analytics with the self-hosted umami instance (docs/21 §6).
 * umami sets no cookies and stores no personal data, so the site needs no
 * consent banner. Page views, referrers and utm_* campaign parameters are
 * recorded by the script itself; the events below add what a page view can't
 * tell: which calls to action people use.
 */

export const umamiScript = {
    src: 'https://a.vantezzen.io/script.js',
    websiteId: '30d3058e-6769-4e7b-8b05-26d4592d5f8e',
    // Only the production host is counted, so local builds and previews stay out.
    domains: 'launchroom.vantezzen.io',
} as const;

/** Where on the site a call to action sits. */
export type Placement =
    | 'hero'
    | 'closing'
    | 'section'
    | 'feature'
    | 'header'
    | 'menu'
    | 'footer'
    | 'open-source'
    | 'not-found'
    // The changelog list and its posts (docs/21 §9).
    | 'changelog'
    // Search landing pages (docs/21 §8), one placement per family.
    | 'alternatives'
    | 'migrate'
    | 'deploy'
    | 'self-host'
    | 'calculator'
    | 'questions';

type Events = {
    /** The install command's copy button. */
    'install-copy': { placement: Placement };
    /** A copy button of a code block in the docs. */
    'docs-code-copy': { kind: 'install' | 'server-join' | 'cli' | 'other'; page: string };
    /** A call-to-action button or link to a docs or feature page. */
    'cta-click': { target: string; placement: Placement };
    /** A link to another site, such as GitHub from the footer. */
    'outbound-click': { target: string; placement: Placement };
    /** A link to the GitHub repository or the author's profile. */
    'github-click': { placement: Placement };
    /** The walkthrough video's play button. */
    'video-play': { page: string };
    /** A link to the changelog's RSS feed. */
    'feed-click': { placement: Placement };
    /** A page that doesn't exist. */
    'not-found': { path: string };
};

export type EventName = keyof Events;

declare global {
    interface Window {
        umami?: { track: (event: string, data?: Record<string, string>) => void };
    }
}

/** Sends an event from a client component. Does nothing while umami isn't loaded (dev, blockers). */
export function track<E extends EventName>(event: E, data: Events[E]): void {
    window.umami?.track(event, data);
}

/**
 * Sends an event once umami has loaded, for events fired on page load: the
 * script loads after the page is interactive. Gives up after five seconds.
 */
export function trackWhenReady<E extends EventName>(event: E, data: Events[E]): () => void {
    let tries = 0;
    const timer = window.setInterval(() => {
        if (window.umami || ++tries > 25) {
            window.clearInterval(timer);
            track(event, data);
        }
    }, 200);
    return () => window.clearInterval(timer);
}

/**
 * The same event as attributes, for links rendered on the server: umami's
 * script sends `data-umami-event` with every `data-umami-event-*` value on click.
 */
export function eventAttributes<E extends EventName>(event: E, data: Events[E]): Record<string, string> {
    const attributes: Record<string, string> = { 'data-umami-event': event };
    for (const [key, value] of Object.entries(data)) {
        attributes[`data-umami-event-${key}`] = String(value);
    }
    return attributes;
}
