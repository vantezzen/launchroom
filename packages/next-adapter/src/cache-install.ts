import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Where the shared cache handlers go inside the project. Next resolves a
 * handler path relative to the dist dir in the standalone server and traces
 * only files under the tracing root, so a handler outside the project (the
 * adapter's own directory in the build container) would be missing from
 * `.next/standalone`. Inside the project it is traced and copied like any
 * server file (README, "Shared cache").
 */
export const CACHE_DIR = path.join('.launchroom', 'next-cache');

export interface CacheHandlerPaths {
  dir: string;
  /** The `cacheHandler` module (ISR, route handlers, fetch cache). */
  handler: string;
  /** The `cacheHandlers.default`/`remote` module (`'use cache'`). */
  useCache: string;
}

export function cacheHandlerPaths(projectDir: string): CacheHandlerPaths {
  const dir = path.join(projectDir, CACHE_DIR);
  return { dir, handler: path.join(dir, 'cache-handler.mjs'), useCache: path.join(dir, 'use-cache-handler.mjs') };
}

/** Whether a configured handler path is one this adapter installed. */
export function isLaunchroomHandler(file: string | undefined): boolean {
  return typeof file === 'string' && file.split(path.sep).join('/').includes('/.launchroom/next-cache/');
}

/**
 * Copies the handler modules (dist/cache/*.mjs, self-contained: no
 * dependencies, ESM whatever the project's package type) into the project and
 * bakes the deployment id into deployment.mjs. Idempotent.
 */
export function installCacheHandler(projectDir: string, deploymentId: string | null, source: string = fileURLToPath(new URL('./cache/', import.meta.url))): CacheHandlerPaths {
  const paths = cacheHandlerPaths(projectDir);
  fs.mkdirSync(paths.dir, { recursive: true });
  for (const name of fs.readdirSync(source)) {
    if (name.endsWith('.mjs') && name !== 'deployment.mjs') {
      fs.copyFileSync(path.join(source, name), path.join(paths.dir, name));
    }
  }
  fs.writeFileSync(
    path.join(paths.dir, 'deployment.mjs'),
    '// Written by @vantezzen/launchroom-next-adapter at build time.\n' + `export const deploymentId = ${JSON.stringify(deploymentId)};\n`,
  );
  return paths;
}
