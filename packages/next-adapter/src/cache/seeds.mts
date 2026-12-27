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

export interface Seed {
  value: unknown;
  lastModified: number;
  cacheControl?: { revalidate?: number | false; expire?: number };
}

export type SeedReader = (key: string, ctx: { kind?: string }) => Promise<Seed | null>;

type FileHandler = { get(key: string, ctx: unknown): Promise<Seed | null> };
type FileHandlerClass = new (options: Record<string, unknown>) => FileHandler;

const KINDS = new Set(['APP_PAGE', 'APP_ROUTE', 'PAGES']);

function nextFileHandler(): FileHandlerClass {
  const require = createRequire(import.meta.url);
  return (require('next/dist/server/lib/incremental-cache/file-system-cache') as { default: FileHandlerClass }).default;
}

/** Seconds until each prerendered path is due again (false: never), from prerender-manifest.json. */
function revalidateTimes(serverDistDir: string): (key: string) => number | false | undefined {
  const manifest = JSON.parse(fs.readFileSync(path.join(serverDistDir, '..', 'prerender-manifest.json'), 'utf8')) as {
    routes?: Record<string, { initialRevalidateSeconds?: number | false }>;
    dynamicRoutes?: Record<string, { fallbackRevalidate?: number | false }>;
  };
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
export function seedReader(options: unknown, load: () => FileHandlerClass = nextFileHandler, now: () => number = Date.now): SeedReader | null {
  const o = options as { serverDistDir?: unknown; fs?: unknown; dev?: unknown } | undefined;
  if (typeof o?.serverDistDir !== 'string' || !o.fs || o.dev) return null;
  try {
    const revalidateOf = revalidateTimes(o.serverDistDir);
    const files = new (load())({ ...o, flushToDisk: false, maxMemoryCacheSize: 0, revalidatedTags: [] });
    return async (key, ctx) => {
      if (!ctx.kind || !KINDS.has(ctx.kind)) return null;
      const seed = await files.get(key, ctx);
      if (!seed?.value) return null;
      const revalidate = seed.cacheControl?.revalidate ?? revalidateOf(key);
      if (revalidate === undefined) return null;
      if (typeof revalidate === 'number' && seed.lastModified + revalidate * 1000 < now()) return null;
      return seed;
    };
  } catch {
    return null;
  }
}
