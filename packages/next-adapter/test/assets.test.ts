import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { describe, it } from 'node:test';

import { assetHeaders } from '../dist/assets.js';
import { finalize } from '../dist/index.js';
import { fakeStandaloneBuild, tmpProject, write } from './helpers.ts';

const all = { source: '/:path*', regex: '^(?:/((?:[^/]+?)(?:/(?:[^/]+?))*))?(?:/)?$' };

describe('hashed assets', () => {
  it('keeps headers that apply to every file, without Cache-Control', () => {
    const rules = [{ ...all, headers: [{ key: 'X-Frame-Options', value: 'DENY' }, { key: 'Cache-Control', value: 'no-store' }] }];
    assert.deepEqual(assetHeaders(rules, '/_next/static'), { 'x-frame-options': 'DENY' });
    assert.deepEqual(assetHeaders([{ source: '/api/:p*', regex: '^/api(?:/.*)?$', headers: [{ key: 'X-A', value: 'b' }] }], '/_next/static'), {});
  });

  it('leaves the files to the app when only Next can work the headers out', () => {
    const h = [{ key: 'X-A', value: 'b' }];
    assert.equal(assetHeaders([{ ...all, has: [{ type: 'header', key: 'x' }], headers: h }], '/_next/static'), null, 'conditional');
    assert.equal(assetHeaders([{ source: '/_next/static/css/:p*', regex: '^/_next/static/css(?:/.*)?$', headers: h }], '/_next/static'), null, 'some files');
    assert.equal(assetHeaders([{ source: '/_next/static/fonts/:p*', regex: '^/_next/static/fonts(?:/.*)?$', headers: h }], '/_next/static'), null, 'a folder the samples miss');
    assert.equal(assetHeaders([{ ...all, headers: [{ key: 'X-A', value: '/:path*' }] }], '/_next/static'), null, 'path parameter');
    assert.equal(assetHeaders([{ ...all, headers: [{ key: 'X-A', value: '{env.SECRET}' }] }], '/_next/static'), null, 'proxy placeholder');
    assert.equal(assetHeaders([{ ...all, headers: [{ key: 'X-A', value: 'x'.repeat(5000) }] }], '/_next/static'), null, 'too large');
  });

  it('reports the folder and path of a build, with basePath and in a monorepo', () => {
    const dir = tmpProject();
    fakeStandaloneBuild(dir, 'apps/web');
    write(path.join(dir, '.next/routes-manifest.json'), JSON.stringify({ basePath: '/shop', headers: [] }));
    assert.deepEqual(finalize({ projectDir: dir }).assets, { dir: '.next/standalone/apps/web/.next/static', path: '/shop/_next/static', headers: {} });
    fs.rmSync(path.join(dir, '.next/routes-manifest.json'));
    assert.equal(finalize({ projectDir: dir }).assets, null);
  });
});
