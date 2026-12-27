// The store both handlers share: entries and tag revalidations in Valkey (or
// Redis) at LAUNCHROOM_NEXT_CACHE_URL, so every replica sees the same pages,
// fetch results and `revalidateTag` calls.
//
// It never fails a render. Any error or timeout is a miss (reads) or is
// dropped (writes). After three failures in a row it stops asking the server
// for 30 seconds and keeps entries in a bounded in-memory LRU of its own, so
// the app keeps serving while the cache node is down; it only loses sharing.
// Without a URL (during `next build`, or off launchroom) the in-memory store
// is all there is.
//
// Keys: `lrn:<deploymentId>:<kind>:<key>`, so a new deployment never serves
// HTML that points at the previous deployment's assets. Tag revalidations
// live in one hash, `lrn:tags`, shared across deployments, so
// `revalidateTag` after a deploy still reaches entries written before it.
import { deploymentId as bakedDeploymentId } from './deployment.mjs';
import { RespClient, type Reply } from './resp.mjs';

/** A tag's revalidation times in ms since the epoch: stale (serve once more, refresh) and expired (miss). */
export interface TagState {
  stale?: number;
  expired?: number;
}

export interface SharedCacheOptions {
  url?: string | undefined;
  deploymentId?: string | null | undefined;
  /** Bytes the in-memory fallback keeps (default 32 MiB). */
  localBytes?: number;
  /** Entries larger than this aren't stored (default 8 MiB). */
  maxEntryBytes?: number;
  connectTimeoutMs?: number;
  commandTimeoutMs?: number;
  /** Failures in a row before the server is skipped (default 3). */
  failureThreshold?: number;
  /** How long it is skipped (default 30 s). */
  cooldownMs?: number;
  now?: () => number;
  log?: (message: string) => void;
}

export const TAGS_KEY = 'lrn:tags';

/** Byte-bounded LRU (a Map keeps insertion order; reads move entries to the end). */
export class LocalStore {
  private readonly entries = new Map<string, { value: Buffer; expiresAt: number }>();
  private bytes = 0;

  constructor(
    private readonly maxBytes: number,
    private readonly now: () => number,
  ) {}

  get(key: string): Buffer | undefined {
    const e = this.entries.get(key);
    if (!e) return undefined;
    this.entries.delete(key);
    if (e.expiresAt && e.expiresAt <= this.now()) {
      this.bytes -= e.value.length;
      return undefined;
    }
    this.entries.set(key, e);
    return e.value;
  }

  set(key: string, value: Buffer, ttlMs?: number): void {
    const old = this.entries.get(key);
    if (old) {
      this.entries.delete(key);
      this.bytes -= old.value.length;
    }
    if (value.length > this.maxBytes) return;
    this.entries.set(key, { value, expiresAt: ttlMs ? this.now() + ttlMs : 0 });
    this.bytes += value.length;
    for (const [k, e] of this.entries) {
      if (this.bytes <= this.maxBytes) break;
      this.entries.delete(k);
      this.bytes -= e.value.length;
    }
  }

  get size(): number {
    return this.entries.size;
  }
}

function tagStateOf(raw: Reply | undefined): TagState | undefined {
  if (raw === null || raw === undefined) return undefined;
  try {
    const o = JSON.parse(Buffer.isBuffer(raw) ? raw.toString('utf8') : String(raw)) as { s?: unknown; e?: unknown };
    const state: TagState = {};
    if (typeof o.s === 'number') state.stale = o.s;
    if (typeof o.e === 'number') state.expired = o.e;
    return state;
  } catch {
    return undefined;
  }
}

function tagStateJSON(state: TagState): string {
  return JSON.stringify({ ...(state.stale !== undefined ? { s: state.stale } : {}), ...(state.expired !== undefined ? { e: state.expired } : {}) });
}

/** Valid deployment ids are URL-safe and bounded (the adapter's own rule). */
function prefixFor(id: string | null | undefined): string {
  return `lrn:${id && /^[A-Za-z0-9_-]{1,64}$/.test(id) ? id : 'default'}:`;
}

export class SharedCache {
  readonly prefix: string;
  readonly maxEntryBytes: number;
  private readonly client: RespClient | null;
  private readonly local: LocalStore;
  private readonly localTags = new Map<string, TagState>();
  private readonly failureThreshold: number;
  private readonly cooldownMs: number;
  private readonly now: () => number;
  private readonly log: (message: string) => void;
  private failures = 0;
  private skipUntil = 0;

  constructor(opts: SharedCacheOptions = {}) {
    this.now = opts.now ?? Date.now;
    this.log = opts.log ?? ((m) => console.warn(m));
    this.prefix = prefixFor(opts.deploymentId);
    this.maxEntryBytes = opts.maxEntryBytes ?? 8 * 1024 * 1024;
    this.local = new LocalStore(opts.localBytes ?? 32 * 1024 * 1024, this.now);
    this.failureThreshold = opts.failureThreshold ?? 3;
    this.cooldownMs = opts.cooldownMs ?? 30_000;
    let client: RespClient | null = null;
    if (opts.url) {
      try {
        client = new RespClient({
          url: opts.url,
          ...(opts.connectTimeoutMs !== undefined ? { connectTimeoutMs: opts.connectTimeoutMs } : {}),
          ...(opts.commandTimeoutMs !== undefined ? { commandTimeoutMs: opts.commandTimeoutMs } : {}),
        });
      } catch (err) {
        this.log(`[launchroom] shared cache: ${(err as Error).message}; caching in memory only`);
      }
    }
    this.client = client;
  }

  /** Whether reads and writes go to the server right now. */
  get remote(): boolean {
    return this.client !== null && this.now() >= this.skipUntil;
  }

  async get(key: string): Promise<Buffer | undefined> {
    const full = this.prefix + key;
    const r = await this.run(['GET', full]);
    if (r === FALLBACK) return this.local.get(full);
    return Buffer.isBuffer(r) ? r : undefined;
  }

  async set(key: string, value: Buffer, ttlMs?: number): Promise<void> {
    if (value.length > this.maxEntryBytes) return;
    const full = this.prefix + key;
    const ttl = ttlMs !== undefined && Number.isFinite(ttlMs) && ttlMs > 0 ? Math.ceil(ttlMs) : undefined;
    const r = await this.run(ttl ? ['SET', full, value, 'PX', String(ttl)] : ['SET', full, value]);
    if (r === FALLBACK) this.local.set(full, value, ttl);
  }

  /** The revalidation times of `tags` (only tags that have any). */
  async tagStates(tags: readonly string[]): Promise<Map<string, TagState>> {
    const out = new Map<string, TagState>();
    const unique = [...new Set(tags)].filter(Boolean);
    if (unique.length === 0) return out;
    const r = await this.run(['HMGET', TAGS_KEY, ...unique]);
    unique.forEach((tag, i) => {
      const state = r === FALLBACK || !Array.isArray(r) ? this.localTags.get(tag) : tagStateOf(r[i]);
      if (state) out.set(tag, state);
    });
    return out;
  }

  /** Like tagStates, but null when the server didn't answer: then nobody knows what other replicas revalidated. */
  async knownTagStates(tags: readonly string[]): Promise<Map<string, TagState> | null> {
    // Asks also without tags: the answer says the server is there.
    const unique = [...new Set([...tags, ''])];
    const r = await this.run(['HMGET', TAGS_KEY, ...unique]);
    if (r === FALLBACK || !Array.isArray(r)) return null;
    const out = new Map<string, TagState>();
    unique.forEach((tag, i) => {
      const state = tagStateOf(r[i]);
      if (state) out.set(tag, state);
    });
    return out;
  }

  /**
   * Records a revalidation of `tags`, like Next's own tags manifest: without
   * durations the tags expire now; with durations they turn stale now and
   * expire after `durations.expire` seconds (if given).
   */
  async updateTags(tags: readonly string[], durations?: { expire?: number }): Promise<void> {
    const unique = [...new Set(tags)].filter(Boolean);
    if (unique.length === 0) return;
    const now = this.now();
    const existing = await this.tagStates(unique);
    const args: string[] = ['HSET', TAGS_KEY];
    for (const tag of unique) {
      const state: TagState = { ...existing.get(tag) };
      if (durations) {
        state.stale = now;
        if (durations.expire !== undefined) state.expired = now + durations.expire * 1000;
      } else {
        state.expired = now;
      }
      this.localTags.set(tag, state);
      args.push(tag, tagStateJSON(state));
    }
    await this.run(args);
  }

  /** Runs a command against the server, or says to use the in-memory store. */
  private async run(args: Array<string | Buffer>): Promise<Reply | typeof FALLBACK> {
    if (!this.remote) return FALLBACK;
    try {
      const r = await this.client!.command(args);
      this.failures = 0;
      return r;
    } catch (err) {
      if (++this.failures >= this.failureThreshold) {
        this.failures = 0;
        this.skipUntil = this.now() + this.cooldownMs;
        this.log(`[launchroom] shared cache unavailable (${(err as Error).message}); caching in memory for ${Math.round(this.cooldownMs / 1000)} s`);
      }
      return FALLBACK;
    }
  }
}

const FALLBACK = Symbol('fallback');

/** Whether any of `tags` expired after `timestamp` (and not in the future). */
export function tagsExpired(states: Map<string, TagState>, timestamp: number, now: number): boolean {
  for (const s of states.values()) {
    if (s.expired !== undefined && s.expired <= now && s.expired > timestamp) return true;
  }
  return false;
}

/** Whether any of `tags` turned stale after `timestamp`. */
export function tagsStale(states: Map<string, TagState>, timestamp: number): boolean {
  for (const s of states.values()) {
    if (s.stale !== undefined && s.stale > timestamp) return true;
  }
  return false;
}

let shared: SharedCache | undefined;

/** The process-wide store both handlers use, configured from the environment. */
export function sharedCache(): SharedCache {
  shared ??= new SharedCache({
    url: process.env.LAUNCHROOM_NEXT_CACHE_URL?.trim() || undefined,
    deploymentId: bakedDeploymentId ?? process.env.NEXT_DEPLOYMENT_ID ?? null,
  });
  return shared;
}

/** Replaces the process-wide store (tests). */
export function setSharedCache(cache: SharedCache | undefined): void {
  shared = cache;
}
