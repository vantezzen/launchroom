// Next's `cacheHandlers` (plural, Next 16): `'use cache'` (`default`) and
// `'use cache: remote'` (`remote`), shared across replicas through the store
// in shared.mts. It follows Next's built-in handler (cache-handlers/default):
// past `revalidate` but within `expire` the entry is still returned and Next
// refreshes it in the background; an expired tag is a miss, a stale tag
// returns the entry once more with `revalidate: -1`.
//
// next.config:
//   cacheHandlers: { default: require.resolve('@vantezzen/launchroom-next-adapter/use-cache-handler'),
//                    remote: require.resolve('@vantezzen/launchroom-next-adapter/use-cache-handler') }
import { frame, unframe } from './codec.mjs';
import { sharedCache, tagsExpired, tagsStale } from './shared.mjs';
async function readAll(stream) {
    const chunks = [];
    const reader = stream.getReader();
    for (;;) {
        const { done, value } = await reader.read();
        if (done)
            break;
        chunks.push(value);
    }
    return Buffer.concat(chunks);
}
function streamOf(bytes) {
    return new ReadableStream({
        start(controller) {
            controller.enqueue(bytes);
            controller.close();
        },
    });
}
/** Creates a handler over `store` (the default export uses the process-wide one). */
export function createUseCacheHandler(store = sharedCache) {
    // A get for a key whose set is still in flight waits for it (Next's rule).
    // Only the promise of this process's own write is kept, never the entry.
    const pending = new Map();
    return {
        async get(cacheKey, _softTags) {
            try {
                await pending.get(cacheKey);
                const raw = await store().get('u:' + cacheKey);
                if (!raw)
                    return undefined;
                const parsed = unframe(raw);
                if (!parsed)
                    return undefined;
                const meta = parsed.header;
                let revalidate = meta.revalidate;
                if (meta.tags.length > 0) {
                    const states = await store().tagStates(meta.tags);
                    if (tagsExpired(states, meta.timestamp, Date.now()))
                        return undefined;
                    if (tagsStale(states, meta.timestamp))
                        revalidate = -1;
                }
                return { ...meta, revalidate, value: streamOf(parsed.body) };
            }
            catch {
                return undefined;
            }
        },
        async set(cacheKey, pendingEntry) {
            let done = () => { };
            const settled = new Promise((resolve) => {
                done = resolve;
            });
            pending.set(cacheKey, settled);
            try {
                const entry = await pendingEntry;
                const body = await readAll(entry.value);
                // An `expire: 0` entry is dynamic: Next renders it on every read.
                if (entry.expire === 0)
                    return;
                const meta = { tags: entry.tags ?? [], stale: entry.stale, timestamp: entry.timestamp, expire: entry.expire, revalidate: entry.revalidate };
                const ttl = Number.isFinite(entry.expire) && entry.expire > 0 ? entry.expire * 1000 : undefined;
                await store().set('u:' + cacheKey, frame(meta, body), ttl);
            }
            catch {
                // A cache that can't store is a cache that misses.
            }
            finally {
                if (pending.get(cacheKey) === settled)
                    pending.delete(cacheKey);
                done();
            }
        },
        async refreshTags() {
            // Tag revalidations are read from the store with each entry.
        },
        async getExpiration(tags) {
            try {
                const states = await store().tagStates(tags);
                let latest = 0;
                for (const s of states.values())
                    latest = Math.max(latest, s.expired ?? 0);
                return latest;
            }
            catch {
                return 0;
            }
        },
        async updateTags(tags, durations) {
            try {
                await store().updateTags(tags, durations);
            }
            catch {
                // Dropped: the entries expire on their own.
            }
        },
    };
}
const handler = createUseCacheHandler();
export default handler;
