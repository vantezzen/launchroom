// A small server; its dependency tree has nanoid 3.3.6 through postcss (CVE-2024-55565, fixed in 3.3.8).
const http = require('node:http');
const { version } = require('nanoid/package.json');
http.createServer((_, res) => res.end(`nanoid ${version}\n`)).listen(process.env.PORT || 3000);
