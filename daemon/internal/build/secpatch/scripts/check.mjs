// launchroom security updates (D140): after the install, list the versions
// the lockfile now has for the patched packages. launchroomd reads the
// lines and decides whether each patch is in place. Runs inside the build
// container; reads only the lockfile and launchroom's own files.
import { readFileSync, writeFileSync } from 'node:fs';

const dir = '/opt/launchroom/security/npm';
const cfg = JSON.parse(readFileSync(`${dir}/check.json`, 'utf8'));
let lock = 'missing';
try {
  lock = readFileSync(`${dir}/status`, 'utf8').trim();
} catch {}
const found = new Map(cfg.names.map((n) => [n, new Set()]));
const add = (name, version) => {
  const set = found.get(name);
  if (set && typeof version === 'string' && version !== '') set.add(version);
};

try {
  const text = readFileSync(cfg.lockfile, 'utf8');
  if (cfg.kind === 'npm') {
    const doc = JSON.parse(text);
    for (const [key, p] of Object.entries(doc.packages ?? {})) {
      const i = key.lastIndexOf('node_modules/');
      if (i < 0 || !p || p.link) continue;
      add(key.slice(i + 'node_modules/'.length), p.version);
    }
  } else if (cfg.kind === 'pnpm') {
    let inPackages = false;
    for (const line of text.split('\n')) {
      if (line === '') continue;
      if (line[0] !== ' ') {
        inPackages = line.startsWith('packages:');
        continue;
      }
      if (!inPackages || !line.startsWith('  ') || line.startsWith('   ') || !line.endsWith(':')) continue;
      let key = line.trim().slice(0, -1).replace(/^['"]|['"]$/g, '').replace(/^\//, '');
      const paren = key.indexOf('(');
      if (paren >= 0) key = key.slice(0, paren);
      const at = key.lastIndexOf('@');
      if (at > 0) add(key.slice(0, at), key.slice(at + 1));
    }
  } else {
    const berry = cfg.kind === 'yarnberry';
    let names = [];
    for (const line of text.split('\n')) {
      if (line === '' || line[0] === '#') continue;
      if (line[0] !== ' ') {
        names = [];
        if (!line.endsWith(':')) continue;
        for (let d of line.slice(0, -1).split(',')) {
          d = d.trim().replace(/^"|"$/g, '');
          const at = d.indexOf('@', 1);
          if (at <= 0) continue;
          const rest = d.slice(at + 1);
          if (!berry || rest.startsWith('npm:') || !rest.includes(':')) names.push(d.slice(0, at));
        }
        continue;
      }
      const m = berry ? /^ {2}version: "?([^"]+)"?$/.exec(line) : /^ {2}version "([^"]+)"$/.exec(line);
      if (m) {
        for (const n of names) add(n, m[1]);
        names = [];
      }
    }
  }
} catch {
  lock = 'unreadable';
}

const lines = [];
for (const [name, versions] of found) {
  lines.push('launchroom-security ' + JSON.stringify({ ecosystem: 'npm', name, lock, versions: [...versions].slice(0, 64) }));
}
writeFileSync('/app/.launchroom-security-npm.txt', lines.join('\n') + '\n');
console.log(lines.join('\n'));
