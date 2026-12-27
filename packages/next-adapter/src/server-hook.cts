// Runs inside the standalone server (server.js requires it, see finalize.ts).
//
// The standalone server builds request.url from the address it listens on, so
// behind a proxy the app sees https://0.0.0.0:3000: the documented
// `NextResponse.redirect(new URL('/login', request.url))` in a route handler
// sends visitors there, and sign-in libraries put it into callback URLs. Next
// has a setting for it (experimental.trustHostHeader), but turns it off in
// every self-hosted build. This hook sets the address from the proxy's
// X-Forwarded-Host and X-Forwarded-Proto (launchroom's edge overwrites both),
// else from Host.
//
// It patches two methods of Next's server class. If a Next version has no
// such methods, it changes nothing.

type Req = { headers: Record<string, string | string[] | undefined>; url?: string };
type Meta = { addRequestMeta(req: Req, key: string, value: unknown): void; getRequestMeta(req: Req, key: string): unknown };
type Middleware = { response?: { headers?: Headers } } | undefined;
type ServerPrototype = {
  attachRequestMeta?: (this: object, req: Req, ...rest: unknown[]) => void;
  runMiddleware?: (this: object, params: { request: Req }) => Promise<Middleware>;
};

const HOST = /^(?:[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?|\[[0-9a-f:.]{2,45}\])(?::\d{1,5})?$/i;
const REWRITE = 'x-middleware-rewrite';

/** The address the visitor used, or null when the headers don't name one. */
function publicOrigin(headers: Req['headers']): string | null {
  const host = headers['x-forwarded-host'] ?? headers.host;
  if (typeof host !== 'string' || !HOST.test(host)) return null;
  const https = String(headers['x-forwarded-proto'] ?? '').split(',')[0]!.trim() === 'https';
  try {
    return new URL(`${https ? 'https' : 'http'}://${host}`).origin;
  } catch {
    return null;
  }
}

function install(server: ServerPrototype, meta: Meta): boolean {
  const { attachRequestMeta, runMiddleware } = server;
  if (typeof attachRequestMeta !== 'function' || typeof runMiddleware !== 'function') return false;

  server.attachRequestMeta = function (req, ...rest) {
    attachRequestMeta.call(this, req, ...rest);
    const origin = publicOrigin(req.headers);
    if (origin && req.url?.startsWith('/')) meta.addRequestMeta(req, 'initURL', origin + req.url);
  };

  // Middleware gets its URL from the server's hostname and port, and Next
  // reads a rewrite as internal only when it is relative to those.
  server.runMiddleware = async function (params) {
    const origin = publicOrigin(params.request.headers);
    if (!origin) return runMiddleware.call(this, params);
    const { hostname, port, protocol } = new URL(origin);
    const self = Object.create(this, {
      fetchHostname: { value: hostname },
      port: { value: port ? Number(port) : protocol === 'https:' ? 443 : 80 },
    }) as object;
    const result = await runMiddleware.call(self, params);
    const headers = result?.response?.headers;
    const target = headers?.get(REWRITE);
    if (headers && target?.startsWith(origin + '/')) headers.set(REWRITE, target.slice(origin.length));
    return result;
  };
  return true;
}

if (process.env.LAUNCHROOM_NEXT_SERVER_HOOK !== 'off') {
  try {
    const next = require('next/dist/server/next-server') as { default: { prototype: ServerPrototype } };
    install(next.default.prototype, require('next/dist/server/request-meta') as Meta);
  } catch {
    // Another layout of Next's files: the app runs as it would without the hook.
  }
}

module.exports = { install, publicOrigin };
