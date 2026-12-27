import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';

import LaunchroomCacheHandler from '../dist/cache/cache-handler.mjs';
import { decode, encode, frame, unframe } from '../dist/cache/codec.mjs';
import { RespClient, encodeCommand, parseRedisUrl, parseReply } from '../dist/cache/resp.mjs';
import { LocalStore, SharedCache, setSharedCache, TAGS_KEY } from '../dist/cache/shared.mjs';
import { createUseCacheHandler, type CacheEntry } from '../dist/cache/use-cache-handler.mjs';
import { applyLaunchroomConfig, buildManifest, installCacheHandler, summarize } from '../dist/index.js';
import { FakeRedis } from './fake-redis.ts';
import { buildCtx, tmpProject } from './helpers.ts';

const quiet = () => {};
const build = { phase: 'phase-production-build', nextVersion: '16.4.2', projectDir: '/app' } as const;

function streamOf(text: string): ReadableStream<Uint8Array> {
  return new ReadableStream({
    start(c) {
      c.enqueue(new TextEncoder().encode(text));
      c.close();
    },
  });
}

async function text(stream: ReadableStream<Uint8Array>): Promise<string> {
  return new Response(stream).text();
}

function entry(value: string, extra: Partial<CacheEntry> = {}): CacheEntry {
  return { value: streamOf(value), tags: [], stale: 300, timestamp: Date.now(), expire: 3600, revalidate: 900, ...extra };
}

describe('RESP', () => {
  it('encodes commands and parses every reply type, also split across chunks', () => {
    assert.equal(encodeCommand(['SET', 'k', Buffer.from('v')]).toString(), '*3\r\n$3\r\nSET\r\n$1\r\nk\r\n$1\r\nv\r\n');
    const all = Buffer.from('+OK\r\n:42\r\n$3\r\nabc\r\n$-1\r\n*2\r\n$1\r\na\r\n$-1\r\n-ERR nope\r\n');
    const values: unknown[] = [];
    for (let at = 0; at < all.length; ) {
      const r = parseReply(all, at);
      assert.notEqual(typeof r, 'symbol');
      if (typeof r === 'symbol') break;
      values.push(r.value);
      at = r.next;
    }
    assert.equal(values[0], 'OK');
    assert.equal(values[1], 42);
    assert.equal((values[2] as Buffer).toString(), 'abc');
    assert.equal(values[3], null);
    assert.deepEqual((values[4] as Array<Buffer | null>).map((v) => v?.toString() ?? null), ['a', null]);
    assert.match((values[5] as Error).message, /nope/);
    assert.equal(typeof parseReply(Buffer.from('$5\r\nab'), 0), 'symbol', 'incomplete bulk string');
  });

  it('reads redis:// and rediss:// URLs and refuses others', () => {
    assert.deepEqual(parseRedisUrl('redis://default:p%40ss@cache:6380/2'), { host: 'cache', port: 6380, tls: false, username: 'default', password: 'p@ss', db: 2 });
    assert.equal(parseRedisUrl('rediss://h').tls, true);
    assert.throws(() => parseRedisUrl('http://h'));
  });

  it('authenticates, pipelines and fails closed on a wrong password', async () => {
    const fake = new FakeRedis('s3cret');
    const url = await fake.start();
    try {
      const client = new RespClient({ url });
      const [a, b, c] = await Promise.all([client.command(['SET', 'a', '1']), client.command(['GET', 'a']), client.command(['GET', 'missing'])]);
      assert.equal(a, 'OK');
      assert.equal((b as Buffer).toString(), '1');
      assert.equal(c, null);
      assert.deepEqual(fake.commands[0], ['AUTH', 'default', 's3cret']);
      client.close();

      const wrong = new RespClient({ url: fake.url('nope') });
      await assert.rejects(wrong.command(['GET', 'a']));
      wrong.close();
    } finally {
      await fake.stop();
    }
  });

  it('times out instead of waiting on a server that stopped answering', async () => {
    const fake = new FakeRedis();
    const url = await fake.start();
    fake.stall = true;
    try {
      const client = new RespClient({ url, commandTimeoutMs: 50 });
      await assert.rejects(client.command(['GET', 'a']), /timed out/);
      client.close();
    } finally {
      await fake.stop();
    }
  });
});

describe('codec', () => {
  it('keeps Buffers and Maps', () => {
    const value = { kind: 'APP_PAGE', html: '<p>', rscData: Buffer.from([0, 1, 2]), segmentData: new Map([['/a', Buffer.from('x')]]) };
    const back = decode<typeof value>(encode(value));
    assert.ok(Buffer.isBuffer(back.rscData));
    assert.deepEqual([...back.rscData], [0, 1, 2]);
    assert.ok(back.segmentData instanceof Map);
    assert.equal(back.segmentData.get('/a')!.toString(), 'x');
    const f = unframe<{ a: number }>(frame({ a: 1 }, Buffer.from('body')))!;
    assert.deepEqual(f.header, { a: 1 });
    assert.equal(f.body.toString(), 'body');
  });

  it('bounds the in-memory store by bytes, oldest first', () => {
    const local = new LocalStore(10, Date.now);
    local.set('a', Buffer.alloc(4));
    local.set('b', Buffer.alloc(4));
    local.get('a');
    local.set('c', Buffer.alloc(4));
    assert.equal(local.get('b'), undefined, 'least recently used goes first');
    assert.ok(local.get('a'));
    assert.ok(local.get('c'));
  });
});

describe('shared cache', () => {
  let fake: FakeRedis;
  let url: string;
  beforeEach(async () => {
    fake = new FakeRedis('pw');
    url = await fake.start();
  });
  afterEach(async () => {
    setSharedCache(undefined);
    await fake.stop();
  });

  it('prefixes keys with the deployment id and passes TTLs', async () => {
    const one = new SharedCache({ url, deploymentId: 'dpl_1', log: quiet });
    const two = new SharedCache({ url, deploymentId: 'dpl_2', log: quiet });
    await one.set('i:/page', Buffer.from('v1'), 60_000);
    assert.equal((await one.get('i:/page'))?.toString(), 'v1');
    assert.equal(await two.get('i:/page'), undefined, 'a new deployment never reads the previous one');
    assert.ok(fake.data.has('lrn:dpl_1:i:/page'));
    assert.ok(fake.commands.some((c) => c[0] === 'SET' && c[3] === 'PX' && c[4] === '60000'));
    assert.equal(new SharedCache({ deploymentId: '../x' }).prefix, 'lrn:default:');
  });

  it('skips entries over the size limit', async () => {
    const c = new SharedCache({ url, maxEntryBytes: 4, log: quiet });
    await c.set('k', Buffer.from('12345'));
    assert.equal(await c.get('k'), undefined);
  });

  it('turns errors into misses and falls back to memory after three failures', async () => {
    const logs: string[] = [];
    const c = new SharedCache({ url, commandTimeoutMs: 50, cooldownMs: 60_000, log: (m) => logs.push(m) });
    await c.set('k', Buffer.from('remote'));
    fake.stall = true;
    assert.equal(await c.get('k'), undefined, 'a timeout is a miss');
    await c.get('k');
    await c.get('k');
    assert.equal(c.remote, false);
    assert.equal(logs.length, 1);
    await c.set('k', Buffer.from('local'));
    assert.equal((await c.get('k'))?.toString(), 'local', 'serves from memory while the server is skipped');
    await c.updateTags(['t']);
    assert.ok((await c.tagStates(['t'])).get('t')?.expired);
  });

  it('works in memory without a URL (during next build)', async () => {
    const c = new SharedCache({ log: quiet });
    await c.set('k', Buffer.from('v'));
    assert.equal((await c.get('k'))?.toString(), 'v');
  });

  it('records tag revalidations in one hash shared by deployments', async () => {
    const c = new SharedCache({ url, deploymentId: 'dpl_1', log: quiet });
    await c.updateTags(['posts']);
    await c.updateTags(['posts'], { expire: 60 });
    const state = (await new SharedCache({ url, deploymentId: 'dpl_2', log: quiet }).tagStates(['posts', 'other'])).get('posts')!;
    assert.ok(state.stale);
    assert.ok(state.expired! > Date.now());
    assert.ok(fake.data.get(TAGS_KEY) instanceof Map);
  });
});

describe('cacheHandler (ISR and fetch cache)', () => {
  let fake: FakeRedis;
  let url: string;
  beforeEach(async () => {
    fake = new FakeRedis();
    url = await fake.start();
  });
  afterEach(async () => {
    setSharedCache(undefined);
    await fake.stop();
  });

  /** A handler as one replica sees it: its own store, the same server. */
  function replica(): LaunchroomCacheHandler {
    setSharedCache(new SharedCache({ url, deploymentId: 'dpl_1', log: quiet }));
    return new LaunchroomCacheHandler({});
  }

  it('shares pages between replicas and expires them on revalidateTag from any replica', async () => {
    const a = replica();
    const b = replica();
    const page = { kind: 'APP_PAGE', html: '<h1>1</h1>', rscData: Buffer.from('rsc'), headers: { 'x-next-cache-tags': '_N_T_/layout,posts' }, status: 200 };
    await a.set('/posts', page, { cacheControl: { revalidate: 60, expire: 3600 } });

    const hit = await b.get('/posts', { kind: 'APP_PAGE' });
    assert.ok(hit);
    assert.equal((hit.value as typeof page).html, '<h1>1</h1>');
    assert.ok(Buffer.isBuffer((hit.value as typeof page).rscData));
    assert.deepEqual(hit.cacheControl, { revalidate: 60, expire: 3600 });

    await new Promise((r) => setTimeout(r, 2));
    await b.revalidateTag('posts');
    assert.equal(await a.get('/posts', { kind: 'APP_PAGE' }), null, 'replica a sees b’s revalidation');

    await a.set('/posts', page, {});
    assert.ok(await b.get('/posts', { kind: 'APP_PAGE' }), 'a fresh entry is served again');
  });

  it('checks fetch entries against their own and the request’s tags', async () => {
    const a = replica();
    const data = { kind: 'FETCH', data: { headers: {}, body: 'e30=', url: 'https://api', status: 200 }, revalidate: 30 };
    await a.set('fetch-key', data, { fetchCache: true, tags: ['api'] });
    assert.ok(await a.get('fetch-key', { kind: 'FETCH', tags: ['api'], softTags: ['_N_T_/'] }));
    await new Promise((r) => setTimeout(r, 2));
    await replica().revalidateTag(['_N_T_/']);
    assert.equal(await a.get('fetch-key', { kind: 'FETCH', tags: ['api'], softTags: ['_N_T_/'] }), null, 'a revalidatePath (soft tag) expires it');
  });

  it('asks Next to render again for a stale tag (revalidateTag with a profile)', async () => {
    const a = replica();
    await a.set('/p', { kind: 'APP_PAGE', html: 'x', headers: { 'x-next-cache-tags': 'p' } }, {});
    await new Promise((r) => setTimeout(r, 2));
    await a.revalidateTag('p', { expire: 3600 });
    const hit = await a.get('/p', { kind: 'APP_PAGE' });
    assert.equal(hit?.lastModified, -1);
  });

  it('is a miss, never an error, when the cache server is gone', async () => {
    const a = replica();
    await fake.stop();
    const started = Date.now();
    assert.equal(await a.get('/x', { kind: 'APP_PAGE' }), null);
    await a.set('/x', { kind: 'APP_PAGE', html: 'y' }, {});
    await a.revalidateTag('t');
    assert.ok(Date.now() - started < 2000);
    fake = new FakeRedis();
    await fake.start();
  });
});

describe('cacheHandlers (use cache)', () => {
  let fake: FakeRedis;
  let url: string;
  beforeEach(async () => {
    fake = new FakeRedis();
    url = await fake.start();
  });
  afterEach(async () => {
    await fake.stop();
  });

  const replica = () => {
    const store = new SharedCache({ url, deploymentId: 'dpl_1', log: quiet });
    return createUseCacheHandler(() => store);
  };

  it('returns a new stream on every get and shares entries between replicas', async () => {
    const a = replica();
    const b = replica();
    await a.set('k', Promise.resolve(entry('hello', { tags: ['t'] })));
    const first = await b.get('k', []);
    const second = await b.get('k', []);
    assert.equal(await text(first!.value), 'hello');
    assert.equal(await text(second!.value), 'hello');
    assert.deepEqual(first!.tags, ['t']);
  });

  it('expires on updateTags from another replica, and stale tags force a refresh', async () => {
    const a = replica();
    const b = replica();
    await a.set('k', Promise.resolve(entry('v', { tags: ['t'], timestamp: Date.now() - 10 })));
    await b.updateTags(['t'], { expire: 3600 });
    assert.equal((await a.get('k', []))?.revalidate, -1);
    await b.updateTags(['t']);
    assert.equal(await a.get('k', []), undefined);
    assert.ok((await a.getExpiration(['t', 'never'])) > 0);
    assert.equal(await a.getExpiration(['never']), 0);
  });

  it('waits for a set in flight and skips dynamic entries', async () => {
    const a = replica();
    let resolve!: (e: CacheEntry) => void;
    const setting = a.set('slow', new Promise<CacheEntry>((r) => (resolve = r)));
    const reading = a.get('slow', []);
    resolve(entry('late'));
    await setting;
    assert.equal(await text((await reading)!.value), 'late');

    await a.set('dyn', Promise.resolve(entry('x', { expire: 0 })));
    assert.equal(await a.get('dyn', []), undefined);
  });

  it('is a miss when the server is gone', async () => {
    const a = replica();
    await fake.stop();
    assert.equal(await a.get('k', []), undefined);
    await a.set('k', Promise.resolve(entry('v')));
    assert.equal(await a.getExpiration(['t']), 0);
    fake = new FakeRedis();
    await fake.start();
  });
});

describe('shared cache config', () => {
  it('points both cache APIs at the installed handlers', () => {
    const r = applyLaunchroomConfig({}, build, { LAUNCHROOM_NEXT_CACHE: 'redis', LAUNCHROOM_DEPLOYMENT_ID: 'dpl_7' });
    assert.equal(r.config.cacheHandler, '/app/.launchroom/next-cache/cache-handler.mjs');
    assert.deepEqual(r.config.cacheHandlers, { default: '/app/.launchroom/next-cache/use-cache-handler.mjs', remote: '/app/.launchroom/next-cache/use-cache-handler.mjs' });
    assert.deepEqual(r.cacheInstall, { projectDir: '/app', deploymentId: 'dpl_7' });
    assert.ok(r.changes.some((c) => c.id === 'cache-handler'));
    assert.deepEqual(r.warnings, []);
  });

  it('keeps the app’s own handler, refuses unknown modes and stays off by default', () => {
    const own = applyLaunchroomConfig({ cacheHandler: '/app/mine.js' }, build, { LAUNCHROOM_NEXT_CACHE: 'redis' });
    assert.equal(own.config.cacheHandler, '/app/mine.js');
    assert.equal(own.cacheInstall, undefined);
    assert.deepEqual(applyLaunchroomConfig({}, build, { LAUNCHROOM_NEXT_CACHE: 'memcached' }).warnings.map((w) => w.id), ['cache-mode-unknown']);
    assert.equal(applyLaunchroomConfig({}, build, {}).config.cacheHandler, undefined);
    assert.equal(applyLaunchroomConfig({}, build, { LAUNCHROOM_NEXT_CACHE: 'local' }).config.cacheHandler, undefined);
  });

  it('installs self-contained handler modules with the deployment id baked in', async () => {
    const dir = tmpProject();
    const paths = installCacheHandler(dir, 'dpl_9');
    const files = fs.readdirSync(paths.dir).sort();
    assert.deepEqual(files, ['cache-handler.mjs', 'codec.mjs', 'deployment.mjs', 'resp.mjs', 'seeds.mjs', 'shared.mjs', 'use-cache-handler.mjs']);
    const { deploymentId } = (await import(path.join(paths.dir, 'deployment.mjs'))) as { deploymentId: string };
    assert.equal(deploymentId, 'dpl_9');
    for (const f of files) {
      const src = fs.readFileSync(path.join(paths.dir, f), 'utf8');
      assert.doesNotMatch(src, /from '(?!\.\/|node:)/, `${f} imports only siblings and node:`);
    }
    const handler = (await import(paths.handler)) as { default: new () => unknown };
    assert.equal(typeof handler.default, 'function');
  });

  it('reports whose handler the build uses', async () => {
    const ours = buildManifest(buildCtx('/app', { config: { output: 'standalone', cacheHandler: '/app/.launchroom/next-cache/cache-handler.mjs', cacheHandlers: { default: '/app/.launchroom/next-cache/use-cache-handler.mjs' } } }));
    assert.equal(ours.cacheHandlerSource, 'launchroom');
    assert.equal(summarize(ours).cacheHandlerSource, 'launchroom');
    const theirs = buildManifest(buildCtx('/app', { config: { output: 'standalone', cacheHandler: '/app/cache.js' } }));
    assert.equal(theirs.cacheHandlerSource, 'own');
    assert.equal(buildManifest(buildCtx('/app')).cacheHandlerSource, null);
  });
});
