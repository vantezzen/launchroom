import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { readAssets, type AssetsInfo } from './assets.js';
import { MANIFEST_FILE, type LaunchroomNextManifest } from './manifest.js';

export interface FinalizeOptions {
  /** The Next.js project directory (where next.config lives). */
  projectDir: string;
  /** The build output directory; default `<projectDir>/.next` or the one recorded in the manifest. */
  distDir?: string;
}

export interface FinalizeResult {
  /** Absolute path of the standalone app directory (contains server.js). */
  appDir: string;
  /** Absolute path of server.js. */
  serverEntry: string;
  copiedPublic: boolean;
  copiedStatic: boolean;
  manifest: LaunchroomNextManifest | null;
  /** The hashed assets a proxy may serve itself; null when only the app can. */
  assets: AssetsInfo | null;
  /** Whether server.js loads the hook that gives the app its public address (server-hook.cts). */
  serverHook: boolean;
}

export class FinalizeError extends Error {
  override name = 'FinalizeError';
}

function readJSON<T>(file: string): T | null {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8')) as T;
  } catch {
    return null;
  }
}

const HOOK_FILE = 'launchroom-server.cjs';
const HOOK_REQUIRE = `require('./${HOOK_FILE}')`;

/**
 * Makes server.js load server-hook.cts right after Next. The edit must match
 * exactly once; otherwise server.js stays as Next wrote it. Idempotent.
 */
function installServerHook(serverEntry: string): boolean {
  const code = fs.readFileSync(serverEntry, 'utf8');
  if (code.includes(HOOK_REQUIRE)) return true;
  if ((code.match(/^require\('next'\);?$/gm) ?? []).length !== 1) return false;
  fs.copyFileSync(fileURLToPath(new URL('./server-hook.cjs', import.meta.url)), path.join(path.dirname(serverEntry), HOOK_FILE));
  fs.writeFileSync(serverEntry, code.replace(/^require\('next'\);?$/m, (line) => `${line}\n${HOOK_REQUIRE}`));
  return true;
}

function copyDir(src: string, dest: string): boolean {
  if (!fs.existsSync(src) || !fs.statSync(src).isDirectory()) return false;
  fs.rmSync(dest, { recursive: true, force: true });
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  // dereference: symlinks in public/ must not dangle inside the image.
  fs.cpSync(src, dest, { recursive: true, dereference: true, force: true });
  return true;
}

/**
 * Completes a standalone build: installs the server hook, copies `public/` and `<distDir>/static` next to
 * the standalone `server.js` (Next leaves them out on purpose: they are meant
 * for a CDN) and places the launchroom manifest there.
 *
 * It has to run after `next build` has exited its standalone step: Next calls
 * the adapter's `onBuildComplete` *before* it (re)writes `.next/standalone`,
 * deleting that directory first (verified for 16.2.0 and 16.4.2). The adapter
 * therefore runs it from a process exit hook, and the `launchroom-next-finalize`
 * CLI runs it explicitly. It is synchronous and idempotent.
 */
export function finalize(opts: FinalizeOptions): FinalizeResult {
  const projectDir = path.resolve(opts.projectDir);
  const distDir = path.resolve(projectDir, opts.distDir ?? '.next');
  const manifest = readJSON<LaunchroomNextManifest>(path.join(distDir, MANIFEST_FILE));

  // required-server-files.json records where the app sits inside the traced
  // standalone tree (relativeAppDir = projectDir relative to the tracing root).
  const rsf = readJSON<{ relativeAppDir?: string }>(path.join(distDir, 'required-server-files.json'));
  const relativeAppDir = rsf?.relativeAppDir ?? '';
  if (path.isAbsolute(relativeAppDir) || relativeAppDir.split(/[\\/]/).includes('..')) {
    throw new FinalizeError(`unexpected relativeAppDir ${JSON.stringify(relativeAppDir)} in required-server-files.json`);
  }
  const appDir = path.join(distDir, 'standalone', relativeAppDir);
  const serverEntry = path.join(appDir, 'server.js');
  if (!fs.existsSync(serverEntry)) {
    throw new FinalizeError(`${path.relative(projectDir, serverEntry)} does not exist: the build did not produce standalone output (is output: 'standalone' set, and did next build succeed?)`);
  }

  const copiedPublic = copyDir(path.join(projectDir, 'public'), path.join(appDir, 'public'));
  const staticDir = path.join(appDir, path.relative(projectDir, distDir), 'static');
  const copiedStatic = copyDir(path.join(distDir, 'static'), staticDir);
  const serverHook = installServerHook(serverEntry);
  const assets = copiedStatic ? readAssets(projectDir, distDir, staticDir) : null;
  if (manifest) {
    fs.writeFileSync(path.join(appDir, MANIFEST_FILE), JSON.stringify(manifest, null, 2) + '\n');
  }
  return { appDir, serverEntry, copiedPublic, copiedStatic, manifest, assets, serverHook };
}
