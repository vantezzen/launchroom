import fs from 'node:fs';
import path from 'node:path';
const SAMPLES = ['chunks/a.js', 'chunks/pages/b.js', 'immutable/chunks/c.js', 'css/d.css', 'media/e.woff2', 'build/_buildManifest.js'];
const MAX_HEADERS = 16;
const MAX_HEADER_BYTES = 4096;
/**
 * The headers next.config's `headers()` adds to every file under `base`, or
 * null when they depend on more than the path (has/missing, a value with
 * path parameters, a rule for some of the files): then only Next can answer.
 * Cache-Control is left out, Next ignores it for these files.
 */
export function assetHeaders(rules, base) {
    const out = {};
    for (const rule of rules) {
        if (typeof rule.regex !== 'string' || !Array.isArray(rule.headers))
            return null;
        let re;
        try {
            re = new RegExp(rule.regex, 'i');
        }
        catch {
            return null;
        }
        const hits = SAMPLES.filter((s) => re.test(`${base}/${s}`)).length;
        if (hits === 0) {
            if (typeof rule.source === 'string' && rule.source.includes('_next/static'))
                return null;
            continue;
        }
        if (hits < SAMPLES.length || rule.has?.length || rule.missing?.length)
            return null;
        for (const { key, value } of rule.headers) {
            if (typeof key !== 'string' || typeof value !== 'string')
                return null;
            const name = key.toLowerCase();
            if (name === 'cache-control')
                continue;
            // Braces are placeholders to a proxy; a parameter of the rule's source is filled in by Next.
            if (/[{}\r\n]/.test(value) || [...String(rule.source ?? '').matchAll(/:([A-Za-z0-9_]+)/g)].some((m) => value.includes(':' + m[1])))
                return null;
            out[name] = value;
        }
    }
    const size = Object.entries(out).reduce((n, [k, v]) => n + k.length + v.length, 0);
    return Object.keys(out).length > MAX_HEADERS || size > MAX_HEADER_BYTES ? null : out;
}
/** The assets of a finished standalone build, or null when only the app can serve them. */
export function readAssets(projectDir, distDir, staticDir) {
    if (!fs.existsSync(staticDir))
        return null;
    try {
        const routes = JSON.parse(fs.readFileSync(path.join(distDir, 'routes-manifest.json'), 'utf8'));
        const base = `${typeof routes.basePath === 'string' ? routes.basePath : ''}/_next/static`;
        const headers = assetHeaders(routes.headers ?? [], base);
        if (!headers)
            return null;
        return { dir: path.relative(projectDir, staticDir).split(path.sep).join('/'), path: base, headers };
    }
    catch {
        return null;
    }
}
