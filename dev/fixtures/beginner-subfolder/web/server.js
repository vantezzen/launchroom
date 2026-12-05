const http = require('node:http')

http
  .createServer((req, res) => res.end('Hello from web/'))
  .listen(process.env.PORT || 3000)
