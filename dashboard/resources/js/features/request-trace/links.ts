import { trace as traceRoute } from '@/routes';

/** The trace page, with a trace to decode or empty for the paste field. */
export function traceHref(trace?: string | null): string {
    return traceRoute(trace ? { query: { t: trace } } : undefined).url;
}

/** The trace page answering "Find a recent request" for an address and an optional ISO time. */
export function findHref(url: string, at?: string | null): string {
    return traceRoute({ query: { url, ...(at ? { at } : {}) } }).url;
}
