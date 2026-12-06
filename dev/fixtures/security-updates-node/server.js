// launchroom dev fixture (D140): a Node server whose lockfile pins two
// vulnerable versions: lodash 4.17.20 (direct, CVE-2021-23337, fixed in
// 4.17.21) and nanoid 3.3.6 (through postcss, CVE-2024-55565, fixed in
// 3.3.8). Security updates patch both at build time; / shows what runs.
import http from 'node:http';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const versions = () => ({
  lodash: require('lodash/package.json').version,
  nanoid: require('nanoid/package.json').version,
});

const server = http.createServer((req, res) => {
  if (req.url === '/health') {
    res.writeHead(200, { 'content-type': 'text/plain' });
    res.end('ok\n');
    return;
  }
  res.writeHead(200, { 'content-type': 'application/json' });
  res.end(JSON.stringify(versions()) + '\n');
});

server.listen(Number(process.env.PORT || 3000), '0.0.0.0');
process.on('SIGTERM', () => server.close(() => process.exit(0)));
