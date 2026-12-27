import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { applyLaunchroomConfig } from '../dist/index.js';

const build = { phase: 'phase-production-build', nextVersion: '16.4.2', projectDir: '/app' } as const;
const ids = (xs: Array<{ id: string }>) => xs.map((x) => x.id);

describe('applyLaunchroomConfig', () => {
  it('forces standalone output without mutating the input', () => {
    const input = { images: {} };
    const r = applyLaunchroomConfig(input, build, {});
    assert.equal(r.config.output, 'standalone');
    assert.equal((input as { output?: string }).output, undefined);
    assert.deepEqual(ids(r.changes), ['output-standalone', 'immutable-assets', 'image-cache-limit']);
    assert.deepEqual(r.warnings, []);
  });

  it('keeps an explicit standalone or export setting', () => {
    assert.deepEqual(ids(applyLaunchroomConfig({ output: 'standalone' }, build, {}).changes), ['immutable-assets', 'image-cache-limit']);
    const exp = applyLaunchroomConfig({ output: 'export' }, build, {});
    assert.equal(exp.config.output, 'export');
    assert.deepEqual(ids(exp.warnings), ['output-export']);
  });

  it('leaves next dev alone', () => {
    const r = applyLaunchroomConfig({}, { ...build, phase: 'phase-development-server' }, { LAUNCHROOM_DEPLOYMENT_ID: 'dpl_1' });
    assert.equal(r.config.output, undefined);
    assert.equal(r.config.deploymentId, undefined);
  });

  it('sets deploymentId from LAUNCHROOM_DEPLOYMENT_ID unless one is set', () => {
    const env = { LAUNCHROOM_DEPLOYMENT_ID: 'dpl_01j9z8x7w6v5t4s3r2q1p0n9n5' };
    assert.equal(applyLaunchroomConfig({}, build, env).config.deploymentId, env.LAUNCHROOM_DEPLOYMENT_ID);

    const kept = applyLaunchroomConfig({ deploymentId: 'mine' }, build, env);
    assert.equal(kept.config.deploymentId, 'mine');
    assert.deepEqual(ids(kept.warnings), ['deployment-id-kept']);

    const same = applyLaunchroomConfig({ deploymentId: env.LAUNCHROOM_DEPLOYMENT_ID }, build, env);
    assert.deepEqual(same.warnings, []);

    const bad = applyLaunchroomConfig({}, build, { LAUNCHROOM_DEPLOYMENT_ID: 'x/../y?' });
    assert.equal(bad.config.deploymentId, undefined);
    assert.deepEqual(ids(bad.warnings), ['deployment-id-invalid']);
  });

  it('limits the image cache and names hashed files permanently where Next supports it', () => {
    const at = (nextVersion: string, input = {}, env = {}) => applyLaunchroomConfig(input, { phase: 'phase-production-build', nextVersion, projectDir: '/app' }, env).config;
    assert.equal(at('16.5.3').supportsImmutableAssets, true);
    assert.equal(at('16.5.3').images?.maximumDiskCacheSize, 512 * 1024 * 1024);
    assert.equal(at('16.2.0').supportsImmutableAssets, undefined);
    assert.equal(at('16.1.6').images, undefined);
    assert.equal(at('').images, undefined);
    assert.equal(at('16.5.3', { output: 'export' }).images, undefined);
    const own = at('16.5.3', { supportsImmutableAssets: false, images: { maximumDiskCacheSize: 0, qualities: [75] } });
    assert.equal(own.supportsImmutableAssets, false);
    assert.deepEqual(own.images, { maximumDiskCacheSize: 0, qualities: [75] });
    assert.equal(at('16.5.3', {}, { LAUNCHROOM_NEXT_CACHE: 'redis' }).images?.customCacheHandler, false);
    assert.equal(at('16.5.3', { images: { customCacheHandler: true } }, { LAUNCHROOM_NEXT_CACHE: 'redis' }).images?.customCacheHandler, true);
  });

  it('sets outputFileTracingRoot and turbopack.root together for a repo root above the project', () => {
    const r = applyLaunchroomConfig(
      { outputFileTracingRoot: '/', turbopack: { root: '/', rules: {} } },
      { ...build, projectDir: '/repo/apps/web' },
      { LAUNCHROOM_REPO_ROOT: '/repo' },
    );
    assert.equal(r.config.outputFileTracingRoot, '/repo');
    assert.deepEqual(r.config.turbopack, { root: '/repo', rules: {} });
    assert.deepEqual(ids(r.changes), ['output-standalone', 'immutable-assets', 'tracing-root', 'image-cache-limit']);
  });

  it('refuses a repo root that does not contain the project', () => {
    const outside = applyLaunchroomConfig({ outputFileTracingRoot: '/app' }, build, { LAUNCHROOM_REPO_ROOT: '/other' });
    assert.equal(outside.config.outputFileTracingRoot, '/app');
    assert.deepEqual(ids(outside.warnings), ['repo-root-outside']);
    assert.deepEqual(ids(applyLaunchroomConfig({}, build, { LAUNCHROOM_REPO_ROOT: 'relative' }).warnings), ['repo-root-invalid']);
  });

  it('sets the shared cache handler and keeps the app’s own', () => {
    const shared = applyLaunchroomConfig({}, build, { LAUNCHROOM_NEXT_CACHE: 'redis' });
    assert.deepEqual(shared.warnings, []);
    assert.ok(ids(shared.changes).includes('cache-handler'));
    const own = applyLaunchroomConfig({ cacheHandlers: { default: '/app/cache.js' } }, build, { LAUNCHROOM_NEXT_CACHE: 'redis' });
    assert.deepEqual(own.warnings, []);
    assert.ok(ids(own.changes).includes('cache-handler-kept'));
    assert.deepEqual(applyLaunchroomConfig({}, build, { LAUNCHROOM_NEXT_CACHE: 'local' }).warnings, []);
  });
});

describe('modifyConfig without a context (Next 15.4 and 15.5)', () => {
  it('treats the call as a production build in the working directory', async () => {
    const { createAdapter, contextFromProcess } = await import('../dist/index.js');
    const lines: string[] = [];
    const adapter = createAdapter({ env: { LAUNCHROOM_DEPLOYMENT_ID: 'dpl_15' }, log: (m) => lines.push(m) });
    const modify = adapter.modifyConfig!;
    const config = await modify({});
    assert.equal(config.output, 'standalone');
    assert.equal(config.deploymentId, 'dpl_15');
    await modify({});
    assert.equal(lines.filter((l) => l.includes("output: 'standalone'")).length, 1, 'logged once per build');

    assert.deepEqual(contextFromProcess({}, '/app'), { phase: 'phase-production-build', nextVersion: '', projectDir: '/app' });
    assert.equal(contextFromProcess({ NEXT_PHASE: 'phase-development-server' }, '/app').phase, 'phase-development-server');
  });

  it('leaves next dev alone when NEXT_PHASE says so', async () => {
    const { createAdapter } = await import('../dist/index.js');
    const adapter = createAdapter({ env: { NEXT_PHASE: 'phase-development-server', LAUNCHROOM_DEPLOYMENT_ID: 'dpl_15' }, log: () => {} });
    const config = await adapter.modifyConfig!({});
    assert.equal(config.output, undefined);
    assert.equal(config.deploymentId, undefined);
  });
});

describe('modifyConfig with only the phase (Next 16)', () => {
  it('takes the project from the working directory', async () => {
    const { createAdapter, completeConfigContext } = await import('../dist/index.js');
    const adapter = createAdapter({ env: { LAUNCHROOM_REPO_ROOT: process.cwd() }, log: () => {} });
    const config = await adapter.modifyConfig!({}, { phase: 'phase-production-build' });
    assert.equal(config.output, 'standalone');
    assert.equal(config.outputFileTracingRoot, process.cwd());

    assert.deepEqual(completeConfigContext({ phase: 'phase-production-build' }, {}, '/repo/apps/web'), {
      phase: 'phase-production-build',
      nextVersion: '',
      projectDir: '/repo/apps/web',
    });
  });
});
