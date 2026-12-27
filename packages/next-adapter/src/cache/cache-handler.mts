// Next's `cacheHandler` (singular): ISR pages, route handler responses and
// the fetch cache, shared across replicas through the store in shared.mts.
//
// next.config: `cacheHandler: require.resolve('@vantezzen/launchroom-next-adapter/cache-handler')`
// with LAUNCHROOM_NEXT_CACHE_URL=redis://… at runtime. On launchroom the
// adapter sets it when LAUNCHROOM_NEXT_CACHE=redis.
//
// Tags: Next keeps revalidated tags in a manifest per process, so a
// `revalidateTag` on one replica never reached the others. Here they are
// stored with the entries, and `get` checks an entry's tags against them:
// an expired tag is a miss, a stale one (revalidateTag with a profile) asks
// Next to render the entry again.
//
// A page the store doesn't have comes from the build output while it is
// current (seeds.mts).
import { decode, encode } from './codec.mjs';
import { seedReader, type SeedReader } from './seeds.mjs';
import { sharedCache, tagsExpired, tagsStale, type SharedCache } from './shared.mjs';

/** Next's header with an ISR entry's tags (implicit path tags included). */
const TAGS_HEADER = 'x-next-cache-tags';

interface StoredEntry {
  /** The value Next passed to set (null for not-found pages). */
  v: unknown;
  /** lastModified, ms since the epoch. */
  m: number;
  /** Fetch entries: their tags. */
  t?: string[];
  /** The entry's cache control (revalidate, expire), returned to Next. */
  c?: unknown;
}

interface GetContext {
  kind?: string;
  tags?: string[];
  softTags?: string[];
}

interface SetContext {
  fetchCache?: boolean;
  tags?: string[];
  cacheControl?: { revalidate?: number | false; expire?: number } | undefined;
}

type Value = { kind?: string; headers?: Record<string, unknown>; tags?: string[] } | null;

function isFetch(value: Value): boolean {
  return value?.kind === 'FETCH';
}

function headerTags(value: Value): string[] {
  const raw = value?.headers?.[TAGS_HEADER];
  return typeof raw === 'string' && raw ? raw.split(',') : [];
}

export default class LaunchroomCacheHandler {
  private readonly store: SharedCache;
  private readonly seed: SeedReader | null;

  constructor(options?: unknown, seeds: (options: unknown) => SeedReader | null = seedReader) {
    this.store = sharedCache();
    // Not during `next build`: without a server there is nothing to start from.
    this.seed = this.store.remote ? seeds(options) : null;
  }

  async get(key: string, ctx: GetContext = {}): Promise<{ value: unknown; lastModified: number; cacheControl?: unknown } | null> {
    try {
      const raw = await this.store.get('i:' + key);
      if (!raw) return await this.fromBuild(key, ctx);
      const entry = decode<StoredEntry>(raw.toString('utf8'));
      const value = entry.v as Value;
      const tags = isFetch(value) ? [...(ctx.tags ?? []), ...(ctx.softTags ?? []), ...(entry.t ?? [])] : headerTags(value);
      let lastModified = entry.m;
      if (tags.length > 0) {
        const states = await this.store.tagStates(tags);
        if (tagsExpired(states, entry.m, Date.now())) return null;
        // -1 makes Next render a page again before answering; an old
        // timestamp makes a fetch result stale (refreshed in the background).
        if (tagsStale(states, entry.m)) lastModified = isFetch(value) ? 0 : -1;
      }
      return { value: entry.v, lastModified, ...(entry.c !== undefined ? { cacheControl: entry.c } : {}) };
    } catch {
      return null;
    }
  }

  /** The build's own copy, unless a tag of it was revalidated since (or the store can't say). */
  private async fromBuild(key: string, ctx: GetContext): Promise<{ value: unknown; lastModified: number; cacheControl?: unknown } | null> {
    if (!this.seed) return null;
    const seed = await this.seed(key, ctx);
    if (!seed) return null;
    const states = await this.store.knownTagStates(headerTags(seed.value as Value));
    if (!states || tagsExpired(states, seed.lastModified, Date.now())) return null;
    return tagsStale(states, seed.lastModified) ? { ...seed, lastModified: -1 } : seed;
  }

  async set(key: string, data: unknown, ctx: SetContext = {}): Promise<void> {
    try {
      const value = data as Value;
      const entry: StoredEntry = { v: data, m: Date.now() };
      if (isFetch(value)) entry.t = ctx.tags ?? value?.tags ?? [];
      if (ctx.cacheControl !== undefined) entry.c = ctx.cacheControl;
      const expire = ctx.cacheControl?.expire;
      const ttl = typeof expire === 'number' && Number.isFinite(expire) && expire > 0 ? expire * 1000 : undefined;
      await this.store.set('i:' + key, Buffer.from(encode(entry)), ttl);
    } catch {
      // A cache that can't store is a cache that misses.
    }
  }

  async revalidateTag(tags: string | string[], durations?: { expire?: number }): Promise<void> {
    try {
      await this.store.updateTags(typeof tags === 'string' ? [tags] : tags, durations);
    } catch {
      // Dropped: the entries expire on their own.
    }
  }

  resetRequestCache(): void {}
}
