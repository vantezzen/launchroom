import assert from 'node:assert/strict';
import path from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';

import LaunchroomCacheHandler from '../dist/cache/cache-handler.mjs';
import { seedReader } from '../dist/cache/seeds.mjs';
import { setSharedCache, SharedCache } from '../dist/cache/shared.mjs';
import { FakeRedis } from './fake-redis.ts';
import { tmpProject, write } from './helpers.ts';

const BUILT = Date.now() - 100_000;
const page = { kind: 'APP_PAGE', html: 'built', headers: { 'x-next-cache-tags': 'posts' } };

/** Next's file handler, holding what the build left on disk. */
class Files {
  async get(key: string) {
    return key.endsWith('/gone') ? null : { value: page, lastModified: BUILT };
  }
}

function options() {
  const dir = tmpProject();
  write(
    path.join(dir, 'prerender-manifest.json'),
    JSON.stringify({ routes: { '/': { initialRevalidateSeconds: false }, '/about': { initialRevalidateSeconds: false }, '/hourly': { initialRevalidateSeconds: 3600 }, '/old': { initialRevalidateSeconds: 60 }, '/gone': { initialRevalidateSeconds: false } } }),
  );
  return { fs: {}, serverDistDir: path.join(dir, 'server') };
}
const seeds = (o: unknown) => seedReader(o, () => Files as never);

describe('build output as the start of the shared cache', () => {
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
  const replica = (withUrl = true) => {
    setSharedCache(new SharedCache({ ...(withUrl ? { url } : {}), deploymentId: 'dpl_1', log: () => {} }));
    return new LaunchroomCacheHandler(options(), seeds);
  };
  const ctx = { kind: 'APP_PAGE' };

  it('serves prerendered pages that are current, under both key formats', async () => {
    const h = replica();
    for (const key of ['/about', '/index', '/hourly', '/route-cache/APP_PAGE/abc/$/about']) assert.equal(((await h.get(key, ctx))?.value as typeof page | undefined)?.html, 'built', key);
    assert.equal(await h.get('/old', ctx), null, 'past its revalidate time');
    assert.equal(await h.get('/unknown', ctx), null, 'not in the manifest');
    assert.equal(await h.get('/gone', ctx), null);
    assert.equal(await h.get('/about', { kind: 'FETCH' }), null, 'pages only');
  });

  it('prefers the shared entry and respects revalidations from other replicas', async () => {
    const [a, b] = [replica(), replica()];
    await b.revalidateTag('posts');
    assert.equal(await a.get('/about', ctx), null);
    await b.set('/about', { ...page, html: 'new' }, {});
    await new Promise((r) => setTimeout(r, 2));
    assert.equal(((await a.get('/about', ctx))?.value as typeof page).html, 'new');
    const c = replica();
    await fake.stop();
    assert.equal(await c.get('/hourly', ctx), null, 'without the server nobody knows what was revalidated');
    fake = new FakeRedis();
    await fake.start();
  });

  it('has no seeds during the build, in development or without Next’s file handler', async () => {
    assert.equal(await replica(false).get('/about', ctx), null);
    assert.equal(seeds({ ...options(), dev: true }), null);
    assert.equal(seeds({}), null);
    assert.equal(
      seedReader(options(), () => {
        throw new Error('moved');
      }),
      null,
    );
  });
});
