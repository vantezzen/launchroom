// The pages `next build` prerendered, read from the build output. Next's own
// handler starts from them; a custom one replaces it, so without this every
// prerendered page would render again on its first request, which also fails
// for pages whose data only exists during the build (files the standalone
// output doesn't have).
//
// It reads them through Next's own file handler, because the file layout
// differs between versions. If that handler can't be loaded, there are no
// seeds and pages render on their first request.
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
const KINDS = new Set(['APP_PAGE', 'APP_ROUTE', 'PAGES']);
function nextFileHandler() {
    const require = createRequire(import.meta.url);
    return require('next/dist/server/lib/incremental-cache/file-system-cache').default;
}
/** Seconds until each prerendered path is due again (false: never), from prerender-manifest.json. */
function revalidateTimes(serverDistDir) {
    const manifest = JSON.parse(fs.readFileSync(path.join(serverDistDir, '..', 'prerender-manifest.json'), 'utf8'));
    return (key) => {
        // Next 16.5 keys: /route-cache/<kind>/<hash>/$/<path>; before: the path.
        const at = key.indexOf('/$/');
        const raw = at === -1 ? key : key.slice(at + 2);
        const pathname = raw === '/index' ? '/' : raw;
        return manifest.routes?.[pathname]?.initialRevalidateSeconds ?? manifest.dynamicRoutes?.[pathname]?.fallbackRevalidate;
    };
}
/**
 * A reader over the build output, or null when there is none. A page past
 * its revalidate time is not returned: it may have been newer in the shared
 * cache before that dropped it.
 */
export function seedReader(options, load = nextFileHandler, now = Date.now) {
    const o = options;
    if (typeof o?.serverDistDir !== 'string' || !o.fs || o.dev)
        return null;
    try {
        const revalidateOf = revalidateTimes(o.serverDistDir);
        const files = new (load())({ ...o, flushToDisk: false, maxMemoryCacheSize: 0, revalidatedTags: [] });
        return async (key, ctx) => {
            if (!ctx.kind || !KINDS.has(ctx.kind))
                return null;
            const seed = await files.get(key, ctx);
            if (!seed?.value)
                return null;
            const revalidate = seed.cacheControl?.revalidate ?? revalidateOf(key);
            if (revalidate === undefined)
                return null;
            if (typeof revalidate === 'number' && seed.lastModified + revalidate * 1000 < now())
                return null;
            return seed;
        };
    }
    catch {
        return null;
    }
}
