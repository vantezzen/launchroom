# @vantezzen/launchroom-next-adapter

A [Next.js Deployment Adapter](https://nextjs.org/docs/app/api-reference/config/next-config-js/adapterPath) (Next.js ≥ 15.4) for self-hosting on [launchroom](https://launchroom.vantezzen.io), or anywhere you run `node server.js` in a container.

It:

- forces `output: 'standalone'`, so the image needs the traced server (~40 MB) instead of all of `node_modules` (~340 MB for a starter app);
- sets `deploymentId` (skew protection, consistent asset URLs across replicas);
- pins `outputFileTracingRoot` when the build context root is known (monorepos);
- copies `public/` and `.next/static` next to the standalone `server.js`, which Next leaves out on purpose;
- writes `launchroom-next-manifest.json` (routes, middleware/proxy, image optimization, ISR routes, server entry) for the launchroom dashboard;
- gives the app its public address behind a proxy: `request.url` in route handlers and `proxy.ts` is `https://your-domain/…` instead of `https://0.0.0.0:3000/…` ([Public address](#public-address));
- limits the disk space for optimized images to 512 MB;
- with `LAUNCHROOM_NEXT_CACHE=redis`, installs a shared cache handler for both Next.js cache APIs, so replicas share ISR, the fetch cache, `'use cache'` and `revalidateTag` through Valkey or Redis ([Shared cache](#shared-cache)).

Zero runtime dependencies (the cache handler has its own small Redis client), ESM, MIT.

## On launchroom

Nothing to do. For Next ≥ 15.4 the `nextjs` build preset injects a vendored, checksum-pinned copy of this package through `NEXT_ADAPTER_PATH`. Your repository and `package.json` are never touched, and nothing is downloaded from npm at build time. The decision shows up as the "launchroom deployment adapter" chip in the build plan; remove the chip to build with plain `next start`.

Your own `adapterPath` in `next.config` takes precedence over `NEXT_ADAPTER_PATH`. launchroom then falls back to its older standalone handling and warns (`own-next-adapter`).

## Elsewhere

```bash
npm install --save-dev @vantezzen/launchroom-next-adapter
```

Either point the environment at it at build time (no config change):

```bash
NEXT_ADAPTER_PATH="$(node -p "require.resolve('@vantezzen/launchroom-next-adapter')")" next build
```

or set it in `next.config.mjs`:

```js
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);

export default {
  adapterPath: require.resolve('@vantezzen/launchroom-next-adapter'),
};
```

Then run `node .next/standalone/server.js` with `HOSTNAME=0.0.0.0` (Docker sets `HOSTNAME` to the container id, and `server.js` binds to it) and `PORT`.

If you'd rather run the finalize step yourself (see [How it works](#how-it-works)), set `LAUNCHROOM_NEXT_FINALIZE=manual` and run the CLI after the build:

```bash
LAUNCHROOM_NEXT_FINALIZE=manual next build && npx launchroom-next-finalize
```

`launchroom-next-finalize [projectDir] [--dist-dir <dir>]` is idempotent. It exits with 1 if there is no standalone output, and prints one `launchroom-next-summary {…}` JSON line that launchroomd reads.

## Environment variables

All of them are optional and, unless noted, read at build time.

| Variable | Effect |
|---|---|
| `LAUNCHROOM_DEPLOYMENT_ID` | Sets `deploymentId` (`[A-Za-z0-9_-]{1,64}`). An explicit `deploymentId` in `next.config` or `NEXT_DEPLOYMENT_ID` wins, with a warning. |
| `LAUNCHROOM_REPO_ROOT` | Absolute path of the build context root. Sets `outputFileTracingRoot` and `turbopack.root` (they must match) if the project is inside it. |
| `LAUNCHROOM_NEXT_FINALIZE` | `manual` disables the exit hook (run `launchroom-next-finalize` yourself). |
| `LAUNCHROOM_NEXT_CACHE` | `redis` installs the shared cache handlers ([Shared cache](#shared-cache)). `local` (the default) leaves Next's own cache. Other values warn (`cache-mode-unknown`). A `cacheHandler`/`cacheHandlers` in `next.config` is always kept (`cache-handler-kept`). |
| `LAUNCHROOM_NEXT_SERVER_HOOK` | Runtime. `off` disables the [public address](#public-address) hook. |
| `LAUNCHROOM_NEXT_CACHE_URL` | Runtime, read by the shared cache handlers: `redis://[user:password@]host[:port][/db]` or `rediss://…`. Without it they cache in memory. |

`next dev` is never modified.

### Config rules

| Setting | Behaviour |
|---|---|
| `output` unset | set to `'standalone'` |
| `output: 'standalone'` | kept |
| `output: 'export'` | kept, with a warning (a static export has no server; launchroom serves it as static files) |
| `deploymentId` set | kept; `LAUNCHROOM_DEPLOYMENT_ID` is ignored with a warning if it differs |
| `supportsImmutableAssets` unset (16.3 and later) | `true`: hashed files get names without `?dpl=`, so browsers keep unchanged ones across deployments. A server must keep serving the files of earlier versions for open pages |
| `images.maximumDiskCacheSize` unset (16.1.7 and later) | 512 MB. Next's default is half of the free disk |
| `images.customCacheHandler` unset, with the shared cache (16.2 and later) | `false`: optimized images stay on each replica's disk |
| `cacheHandler` / `cacheHandlers` | kept and reported in the manifest (`cacheHandlerSource: "own"`) |

## Manifest

`.next/launchroom-next-manifest.json`, copied to `.next/standalone/launchroom-next-manifest.json`:

```jsonc
{
  "schemaVersion": 1,
  "adapter": { "name": "launchroom", "version": "0.4.0" },
  "nextVersion": "16.4.2",
  "buildId": "…",
  "deploymentId": "dpl_…",
  "output": "standalone",
  "basePath": "",
  "trailingSlash": false,
  "standalone": { "appDir": ".next/standalone", "serverEntry": ".next/standalone/server.js" },
  "middleware": { "present": true, "runtime": "nodejs", "matchers": ["/((?!_next/static).*)"] },
  "imageOptimization": { "enabled": true, "loader": "default", "sharp": true, "remotePatterns": 0 },
  "cacheHandler": false,
  "cacheHandlerSource": null,
  "routes": { "appPages": 2, "appRoutes": 1, "pages": 0, "pagesApi": 0, "edge": 0, "staticFiles": 11,
              "truncated": false, "list": [{ "pathname": "/", "kind": "app-page", "runtime": "nodejs" }] },
  "prerenders": { "static": 1, "isr": [{ "pathname": "/isr", "route": "/isr", "revalidate": 60 }] },
  "warnings": []
}
```

Route lists leave out `.rsc` variants and internal pages (`/_not-found`, …) and are capped at 500 entries. `imageOptimization.enabled` comes from the config: on unless `images.unoptimized` is set or a custom loader is used. `sharp` says whether `sharp` resolves from the project.

## Multi-replica checklist

- Set `NEXT_SERVER_ACTIONS_ENCRYPTION_KEY` as a **build** variable; it is embedded in the build output. launchroom generates one per service when you haven't set it.
- Run every replica from the same image. launchroom builds once and promotes the image, and `deploymentId` stays the same.
- Share ISR, the fetch cache, `'use cache'` and `revalidateTag` between replicas: set `LAUNCHROOM_NEXT_CACHE=redis` at build time and `LAUNCHROOM_NEXT_CACHE_URL` at runtime ([Shared cache](#shared-cache)). launchroom does this itself when an app runs more than one replica.

## Shared cache

With `LAUNCHROOM_NEXT_CACHE=redis` at build time, `modifyConfig` copies the handler modules into `<project>/.launchroom/next-cache/` (with the build's `deploymentId` baked into `deployment.mjs`) and sets:

- `cacheHandler` to `cache-handler.mjs`: ISR pages, route handler responses, the fetch cache (`unstable_cache` included);
- `cacheHandlers.default` and `cacheHandlers.remote` to `use-cache-handler.mjs`: `'use cache'` and `'use cache: remote'` (Next 16; Next 15 ignores the top-level key).

At runtime both read `LAUNCHROOM_NEXT_CACHE_URL` and share one connection per process.

- **Keys**: `lrn:<deploymentId>:i:<key>` and `lrn:<deploymentId>:u:<key>`, Next's keys kept whole. A new deployment never reads another deployment's entries.
- **Tags**: revalidations go into one hash, `lrn:tags` (tag → `{s: stale, e: expired}` in ms), shared by all deployments. Every read checks the entry's tags against it: an expired tag is a miss, a stale tag (`revalidateTag(tag, profile)`) asks Next to render again. That is how `revalidateTag` on one replica reaches the others; Next's own tags manifest is per process.
- **TTLs**: from the entry's `expire`. Entries over 8 MB and dynamic `'use cache'` entries (`expire: 0`) aren't stored.
- **Failures**: any error or timeout (500 ms) is a miss, and writes are dropped. After three failures in a row the handlers keep entries in a 32 MB in-memory LRU for 30 seconds, then try the server again. Without a URL they only use memory.
- **Prerendered pages**: a page the server doesn't have is read from the build output, through Next's own file handler, while it is within its revalidate time and none of its tags was revalidated since. If the server can't be asked, the page renders. `next build` loads the handlers without a URL and caches in memory.

Why the files go into the project: Next records handler paths relative to the dist dir in `required-server-files.json` and traces only files under `outputFileTracingRoot` into `.next/standalone` (verified on 16.4.2). A handler in the adapter's own directory outside the project would be missing from the standalone output; inside the project it is traced and copied like any server file. The modules are `.mjs`, so they load as ESM whatever the project's `type`.

The handlers work without launchroom:

```js
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);

export default {
  cacheHandler: require.resolve('@vantezzen/launchroom-next-adapter/cache-handler'),
  cacheHandlers: {
    default: require.resolve('@vantezzen/launchroom-next-adapter/use-cache-handler'),
    remote: require.resolve('@vantezzen/launchroom-next-adapter/use-cache-handler'),
  },
};
```

Use a Valkey or Redis with an eviction policy such as `allkeys-lru` and a `maxmemory`; never the one your job queue uses (queues need `noeviction`).

## Public address

The standalone server builds `request.url` from the address it listens on. Behind a proxy, the documented `NextResponse.redirect(new URL('/login', request.url))` in a route handler then sends visitors to `https://0.0.0.0:3000/login`. Next's `experimental.trustHostHeader` doesn't help: self-hosted builds write it as `false`.

`finalize()` copies `launchroom-server.cjs` next to `server.js` and loads it after `require('next')`. It takes the address from `X-Forwarded-Host` and `X-Forwarded-Proto`, else from `Host`. **Your proxy must overwrite these headers**, otherwise a client chooses the address your app sees. launchroom's edge does. A `server.js` in another format is left unchanged, with a warning.

## Hashed files

The summary line's `assets` says where the hashed files are (`dir`, relative to the project), the URL path they are served at (`path`) and the headers `next.config` sets on all of them (`headers`), for a proxy that serves them itself. It is `null` when `headers()` has conditions, path parameters or rules for some of the files.

## How it works

Verified against the published `next` packages 15.4.0, 15.5.0, 16.2.0, 16.4.2 and 16.5.3. Re-check these points when raising the supported Next version.

### Loading

- `adapterPath` is a stable config key since Next 16.2.0 (it moved from `experimental.adapterPath`; the old key still works with a warning).
- `NEXT_ADAPTER_PATH` is only the default of `adapterPath`, so an `adapterPath` in `next.config` wins over the environment.
- Next loads the adapter with `import(pathToFileURL(require.resolve(adapterPath)))`, resolved from Next's own module. A package name only resolves where Next can see it; an absolute path works anywhere. The module is ESM with a default export (`default` is taken when present).

### Hooks

The adapter implements both hooks of Next's `NextAdapter` interface:

- `modifyConfig(config, { phase, nextVersion, projectDir })` runs after Next applied its defaults and validation, for every command that loads the config, `next dev` included (the adapter returns the config unchanged in `phase-development-server`). The config is complete: `outputFileTracingRoot` and `turbopack.root` are resolved (Next requires them to be equal, so the adapter sets both), and `NEXT_DEPLOYMENT_ID` is already copied into `deploymentId`, which is why it wins over `LAUNCHROOM_DEPLOYMENT_ID`.
- `onBuildComplete({ routing, outputs, projectDir, repoRoot, distDir, config, nextVersion, buildId })` builds the manifest from `outputs` (`pages`, `pagesApi`, `appPages`, `appRoutes`, `prerenders`, `staticFiles`, `middleware`). `appPages` also lists the `.rsc` variant of each page, and `middleware` covers both `middleware.ts` and `proxy.ts`.

### Older Next versions

Next has read `NEXT_ADAPTER_PATH` (then `experimental.adapterPath`) since 15.4, but the hooks got their full arguments only over time. The adapter fills in what a version leaves out, so the result is the same from 15.4 on:

| Next | `modifyConfig` context | `onBuildComplete` context |
| --- | --- | --- |
| 15.4.0 | none | never called: no manifest and no summary line |
| 15.4.1 and later, 15.5 | none | `{ routes, outputs }`, `outputs` a flat list of `{ type, … }` |
| 16.0, 16.1 | `{ phase }` | complete (`routes` instead of `routing`) |
| 16.2 | `{ phase, nextVersion }` | complete |
| 16.3 and later | `{ phase, nextVersion, projectDir }` | complete |

- A missing phase comes from `NEXT_PHASE` (a production build when it is unset), a missing project directory is the working directory of `next build` (turbo, pnpm `--filter` and npm `--workspace` all run it in the app's folder).
- On 15.x, `onBuildComplete` uses the config `modifyConfig` returned, `<distDir>/BUILD_ID` and the `next` package the project resolves. The flat output list is grouped by `type`. Next 15.5 reports every prerendered page with a revalidate of at least 1 s, so the revalidate times come from `prerender-manifest.json` instead.

### Why the copy runs after `next build`

Next calls `onBuildComplete` **before** it writes `.next/standalone`, and the standalone step deletes that directory first. Anything the hook wrote there would be lost. So:

1. `onBuildComplete` writes the manifest to `<distDir>/launchroom-next-manifest.json`.
2. `finalize()` runs after `next build`: it reads `relativeAppDir` from `<distDir>/required-server-files.json` to find `server.js` inside the traced tree (monorepos), copies `public/` and `<distDir>/static` next to it and places the manifest there. It is synchronous and idempotent.
3. By default `onBuildComplete` registers a `process.once('exit')` hook that runs `finalize()` when `next build` exits with code 0, and sets exit code 1 if it fails. With `LAUNCHROOM_NEXT_FINALIZE=manual` you run `launchroom-next-finalize` instead (launchroom builds do this).

A comment in Next's build code says `output: 'standalone'` might later be disallowed together with an `onBuildComplete` adapter. If that happens, the adapter has to assemble the server from `outputs` (route outputs carry complete traced file lists) or drop `onBuildComplete`.

### Runtime

- The standalone `server.js` uses the config embedded at build time and runs neither the config defaults nor `modifyConfig`. The embedded config still names `adapterPath`, but nothing imports it, so the adapter doesn't need to be in the runtime image.
- With an adapter set, Next writes prerender cache files under route cache keys and the standalone step copies them, so ISR pages work from standalone output.
- Asset URLs carry `?dpl=<deploymentId>`.

### Size

Fixture `dev/fixtures/next-adapter` (Next 16.4.2, arm64):

| | Size |
|---|---|
| `node_modules` after `npm ci` | 338 MB |
| `.next/standalone` (traced server + deps) | 41 MB |
| launchroom image (Railpack) with the adapter | 692 MB (app layer 40.8 MB) |
| launchroom image with `next start` | 1083 MB |

The hooks add milliseconds to `next build`.

## API

```ts
import adapter, { createAdapter, applyLaunchroomConfig, buildManifest, summarize, finalize } from '@vantezzen/launchroom-next-adapter';
```

`createAdapter({ env, log, finalizeOnExit })` returns a fresh adapter (the default export uses `process.env`). The pure helpers are exported for testing and tooling.

## Development

Everything runs in Docker from the repository root:

```bash
make test-next-adapter   # npm ci, tsc, node:test
make next-adapter        # ...and vendor dist/ into launchroomd (daemon/internal/build/nextadapter, SHA256SUMS)
```

See [RELEASING.md](RELEASING.md) for publishing.
