import os from 'node:os';

import { connection } from 'next/server';

// What the app sees of the request, and which replica answered.
export async function GET(request) {
  await connection();
  const h = request.headers;
  return Response.json({ host: os.hostname(), url: request.url, hostHeader: h.get('host'), proto: h.get('x-forwarded-proto'), forwardedHost: h.get('x-forwarded-host') });
}
