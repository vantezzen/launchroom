import path from 'node:path';

import { cacheHandlerPaths } from './cache-install.js';
import { atLeast } from './semver.js';
import type { Env, Logger, ModifyConfigContext, NextConfigLike } from './types.js';

/** launchroom deployment ids (and anything else Next embeds as `?dpl=`): URL-safe, bounded. */
const DEPLOYMENT_ID = /^[A-Za-z0-9_-]{1,64}$/;

/** What optimized images may take of a container's disk (next.config wins). */
export const IMAGE_CACHE_BYTES = 512 * 1024 * 1024;

export interface ConfigChange {
  /** Machine-readable id of the decision ("output-standalone", "deployment-id", …). */
  id: string;
  message: string;
}

export interface ConfigResult {
  config: NextConfigLike;
  changes: ConfigChange[];
  warnings: ConfigChange[];
  /** Set when the config points at the shared cache handlers: the adapter copies them into the project (cache-install.ts). */
  cacheInstall?: CacheInstall;
}

export interface CacheInstall {
  projectDir: string;
  deploymentId: string | null;
}

/**
 * The pure part of `modifyConfig`: returns a new config object (the input is
 * not mutated) plus what was changed and why. Explicit user settings win
 * whenever they are compatible with running on launchroom; incompatible ones
 * are kept and reported as warnings, never silently overridden.
 */
export function applyLaunchroomConfig(input: NextConfigLike, ctx: ModifyConfigContext, env: Env): ConfigResult {
  const config: NextConfigLike = { ...input };
  const changes: ConfigChange[] = [];
  const warnings: ConfigChange[] = [];

  // `next dev` keeps the user's config untouched (NEXT_ADAPTER_PATH is only set
  // for builds by launchroom, but users may set adapterPath themselves).
  if (ctx.phase === 'phase-development-server') {
    return { config, changes, warnings };
  }

  // 1. Standalone output: small image, `node server.js` without full node_modules.
  if (config.output === undefined || config.output === null) {
    config.output = 'standalone';
    changes.push({ id: 'output-standalone', message: "output: 'standalone'" });
  } else if (config.output === 'export') {
    warnings.push({
      id: 'output-export',
      message: "output: 'export' is set: the app is built as a static export, launchroom serves it as static files (no server, no ISR, no middleware).",
    });
  } else if (config.output !== 'standalone') {
    warnings.push({ id: 'output-unknown', message: `Unknown output ${JSON.stringify(config.output)} kept; launchroom expects 'standalone'.` });
  }

  // 2. deploymentId: skew protection and consistent asset URLs across replicas.
  const deploymentId = env.LAUNCHROOM_DEPLOYMENT_ID?.trim();
  if (deploymentId) {
    if (!DEPLOYMENT_ID.test(deploymentId)) {
      warnings.push({ id: 'deployment-id-invalid', message: 'LAUNCHROOM_DEPLOYMENT_ID is not a valid deployment id; deploymentId left unchanged.' });
    } else if (config.deploymentId && config.deploymentId !== deploymentId) {
      warnings.push({
        id: 'deployment-id-kept',
        message: `deploymentId is already set (${config.deploymentId}, from next.config or NEXT_DEPLOYMENT_ID); keeping it instead of the launchroom deployment id.`,
      });
    } else if (!config.deploymentId) {
      config.deploymentId = deploymentId;
      changes.push({ id: 'deployment-id', message: `deploymentId: ${deploymentId}` });
    }
  }

  // Hashed files get names without ?dpl= (Next 16.3), so browsers keep the
  // unchanged ones across deployments.
  if (atLeast(ctx.nextVersion, 16, 3) && config.output === 'standalone' && config.supportsImmutableAssets === undefined) {
    config.supportsImmutableAssets = true;
    changes.push({ id: 'immutable-assets', message: 'supportsImmutableAssets: true' });
  }

  // 3. Output file tracing root: the root of what is available in the build
  //    (launchroom's build context), so standalone traces workspace packages
  //    and Next does not walk above it looking for lockfiles.
  const repoRoot = env.LAUNCHROOM_REPO_ROOT?.trim();
  if (repoRoot) {
    const rel = path.relative(repoRoot, ctx.projectDir);
    if (!path.isAbsolute(repoRoot)) {
      warnings.push({ id: 'repo-root-invalid', message: 'LAUNCHROOM_REPO_ROOT must be an absolute path; outputFileTracingRoot left unchanged.' });
    } else if (rel.startsWith('..') || path.isAbsolute(rel)) {
      warnings.push({ id: 'repo-root-outside', message: `The project (${ctx.projectDir}) is not inside LAUNCHROOM_REPO_ROOT (${repoRoot}); outputFileTracingRoot left unchanged.` });
    } else if (config.outputFileTracingRoot !== repoRoot) {
      // Next resolves both before modifyConfig and requires them to match.
      config.outputFileTracingRoot = repoRoot;
      config.turbopack = { ...(config.turbopack ?? {}), root: repoRoot };
      changes.push({ id: 'tracing-root', message: `outputFileTracingRoot: ${repoRoot}` });
    }
  }

  // 4. Optimized images: Next keeps them in the container, by default up to
  //    half of the server's free disk (limit since 16.1.7).
  if (atLeast(ctx.nextVersion, 16, 1, 7) && config.output === 'standalone' && config.images?.maximumDiskCacheSize === undefined) {
    config.images = { ...(config.images ?? {}), maximumDiskCacheSize: IMAGE_CACHE_BYTES };
    changes.push({ id: 'image-cache-limit', message: `images.maximumDiskCacheSize: ${IMAGE_CACHE_BYTES / 1024 / 1024} MB` });
  }

  // 5. Shared cache (LAUNCHROOM_NEXT_CACHE=redis): the adapter's handlers for
  //    both cache APIs, reading LAUNCHROOM_NEXT_CACHE_URL at runtime. Next 15
  //    ignores the top-level cacheHandlers (it read experimental.cacheHandlers),
  //    so setting it is harmless there. The app's own handler always wins.
  let cacheInstall: CacheInstall | undefined;
  const cache = env.LAUNCHROOM_NEXT_CACHE?.trim();
  if (cache && cache !== 'local') {
    const hasHandler = Boolean(config.cacheHandler) || Object.values(config.cacheHandlers ?? {}).some(Boolean);
    if (hasHandler) {
      changes.push({ id: 'cache-handler-kept', message: 'Using the cache handler from next.config.' });
    } else if (cache !== 'redis') {
      warnings.push({
        id: 'cache-mode-unknown',
        message: `LAUNCHROOM_NEXT_CACHE=${cache} is not a cache this adapter knows (use redis or local); ISR and revalidateTag stay per replica.`,
      });
    } else {
      const paths = cacheHandlerPaths(ctx.projectDir);
      config.cacheHandler = paths.handler;
      config.cacheHandlers = { ...(config.cacheHandlers ?? {}), default: paths.useCache, remote: paths.useCache };
      // Optimized images stay on each replica's disk: in the small shared
      // cache they would push out pages. Next plans to turn this on by default.
      if (atLeast(ctx.nextVersion, 16, 2) && config.images?.customCacheHandler === undefined) {
        config.images = { ...(config.images ?? {}), customCacheHandler: false };
      }
      cacheInstall = { projectDir: ctx.projectDir, deploymentId: config.deploymentId || null };
      changes.push({ id: 'cache-handler', message: 'Shared cache: cacheHandler and cacheHandlers use LAUNCHROOM_NEXT_CACHE_URL at runtime.' });
    }
  }

  return cacheInstall ? { config, changes, warnings, cacheInstall } : { config, changes, warnings };
}


export function logConfigResult(result: ConfigResult, log: Logger): void {
  for (const c of result.changes) log(`[launchroom] ${c.message}`);
  for (const w of result.warnings) log(`[launchroom] warning: ${w.message}`);
}
