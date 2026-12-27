import fs from 'node:fs';
import path from 'node:path';

/**
 * The build's hashed assets, for a proxy that serves them itself and keeps
 * those of earlier deployments (launchroom's edge, docs/05 §4.5).
 */
export interface AssetsInfo {
  /** The folder in the standalone output, relative to the project directory (".next/standalone/.next/static"). */
  dir: string;
  /** The URL path it is served at, with basePath ("/_next/static"). */
  path: string;
  /** Response headers next.config sets on every file there. */
  headers: Record<string, string>;
}

interface HeaderRule {
  source?: unknown;
  regex?: unknown;
  has?: unknown[];
  missing?: unknown[];
  headers?: Array<{ key?: unknown; value?: unknown }>;
}

const SAMPLES = ['chunks/a.js', 'chunks/pages/b.js', 'immutable/chunks/c.js', 'css/d.css', 'media/e.woff2', 'build/_buildManifest.js'];
const MAX_HEADERS = 16;
const MAX_HEADER_BYTES = 4096;

/**
 * The headers next.config's `headers()` adds to every file under `base`, or
 * null when they depend on more than the path (has/missing, a value with
 * path parameters, a rule for some of the files): then only Next can answer.
 * Cache-Control is left out, Next ignores it for these files.
 */
export function assetHeaders(rules: HeaderRule[], base: string): Record<string, string> | null {
  const out: Record<string, string> = {};
  for (const rule of rules) {
    if (typeof rule.regex !== 'string' || !Array.isArray(rule.headers)) return null;
    let re: RegExp;
    try {
      re = new RegExp(rule.regex, 'i');
    } catch {
      return null;
    }
    const hits = SAMPLES.filter((s) => re.test(`${base}/${s}`)).length;
    if (hits === 0) {
      if (typeof rule.source === 'string' && rule.source.includes('_next/static')) return null;
      continue;
    }
    if (hits < SAMPLES.length || rule.has?.length || rule.missing?.length) return null;
    for (const { key, value } of rule.headers) {
      if (typeof key !== 'string' || typeof value !== 'string') return null;
      const name = key.toLowerCase();
      if (name === 'cache-control') continue;
      // Braces are placeholders to a proxy; a parameter of the rule's source is filled in by Next.
      if (/[{}\r\n]/.test(value) || [...String(rule.source ?? '').matchAll(/:([A-Za-z0-9_]+)/g)].some((m) => value.includes(':' + m[1]))) return null;
      out[name] = value;
    }
  }
  const size = Object.entries(out).reduce((n, [k, v]) => n + k.length + v.length, 0);
  return Object.keys(out).length > MAX_HEADERS || size > MAX_HEADER_BYTES ? null : out;
}

/** The assets of a finished standalone build, or null when only the app can serve them. */
export function readAssets(projectDir: string, distDir: string, staticDir: string): AssetsInfo | null {
  if (!fs.existsSync(staticDir)) return null;
  try {
    const routes = JSON.parse(fs.readFileSync(path.join(distDir, 'routes-manifest.json'), 'utf8')) as { basePath?: unknown; headers?: HeaderRule[] };
    const base = `${typeof routes.basePath === 'string' ? routes.basePath : ''}/_next/static`;
    const headers = assetHeaders(routes.headers ?? [], base);
    if (!headers) return null;
    return { dir: path.relative(projectDir, staticDir).split(path.sep).join('/'), path: base, headers };
  } catch {
    return null;
  }
}
