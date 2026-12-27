import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { describe, it } from 'node:test';

import { finalize } from '../dist/index.js';
import { fakeStandaloneBuild, tmpProject, write } from './helpers.ts';

type Req = { headers: Record<string, string>; url: string; meta?: Record<string, unknown> };
const { install, publicOrigin } = createRequire(import.meta.url)('../dist/server-hook.cjs') as {
  install(server: object, meta: object): boolean;
  publicOrigin(headers: Record<string, string>): string | null;
};
const meta = {
  addRequestMeta: (req: Req, key: string, value: unknown) => void ((req.meta ??= {})[key] = value),
  getRequestMeta: (req: Req, key: string) => req.meta?.[key],
};
const edge = { 'x-forwarded-host': 'shop.example:8443', 'x-forwarded-proto': 'https', host: 'other' };

/** A stand-in for Next's server class: middleware rewrites to `target`. */
function fakeServer(target: string) {
  class Server {
    fetchHostname = '0.0.0.0';
    port = 3000;
    seen = '';
    attachRequestMeta(req: Req) {
      meta.addRequestMeta(req, 'initURL', 'https://0.0.0.0:3000' + req.url);
    }
    async runMiddleware(_params: { request: Req }) {
      const at = `${this.fetchHostname}:${this.port}`;
      return { at, response: { headers: new Headers({ 'x-middleware-rewrite': target }) } };
    }
  }
  assert.equal(install(Server.prototype, meta), true);
  return new Server();
}

describe('server hook', () => {
  it('takes the address from the proxy, else from Host, and refuses anything that is no host', () => {
    assert.equal(publicOrigin(edge), 'https://shop.example:8443');
    assert.equal(publicOrigin({ host: 'web:3000' }), 'http://web:3000');
    assert.equal(publicOrigin({ host: '[::1]:3000' }), 'http://[::1]:3000');
    for (const host of ['', 'a/b', 'a@b', 'a b', 'user:pw@evil.example', 'a.example, b.example', 'a:123456']) assert.equal(publicOrigin({ host }), null, host);
  });

  it('gives the request and middleware the public address, for this request only', async () => {
    const server = fakeServer('https://shop.example:8443/api/x?y=1');
    const req: Req = { headers: edge, url: '/a?b=c' };
    server.attachRequestMeta(req);
    assert.equal(req.meta?.['initURL'], 'https://shop.example:8443/a?b=c');
    const r = await server.runMiddleware({ request: req });
    assert.equal(r.at, 'shop.example:8443');
    assert.equal(r.response.headers.get('x-middleware-rewrite'), '/api/x?y=1', 'an own rewrite stays internal');
    assert.equal(server.fetchHostname, '0.0.0.0');
  });

  it('keeps rewrites to other sites', async () => {
    for (const target of ['https://shop.example.evil/x', 'https://api.example/x']) {
      const r = await fakeServer(target).runMiddleware({ request: { headers: { ...edge, 'x-forwarded-host': 'shop.example' }, url: '/' } });
      assert.equal(r.response.headers.get('x-middleware-rewrite'), target);
    }
  });

  it('changes nothing on a server class without these methods', () => {
    assert.equal(install({}, meta), false);
  });

  it('is loaded by server.js once, and only by one it knows', () => {
    const dir = tmpProject();
    fakeStandaloneBuild(dir);
    const file = path.join(dir, '.next/standalone/server.js');
    assert.equal(finalize({ projectDir: dir }).serverHook, false);
    assert.equal(fs.readFileSync(file, 'utf8'), '// server');
    write(file, "const path = require('path')\n\nrequire('next')\nconst { startServer } = require('next/dist/server/lib/start-server')\n");
    for (let i = 0; i < 2; i++) assert.equal(finalize({ projectDir: dir }).serverHook, true);
    assert.equal(fs.readFileSync(file, 'utf8').split("require('./launchroom-server.cjs')").length, 2);
    assert.ok(fs.existsSync(path.join(dir, '.next/standalone/launchroom-server.cjs')));
  });
});
