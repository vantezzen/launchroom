import os from 'node:os';

import { connection } from 'next/server';

import { legacyValue, useCacheValue } from '../../../lib/values.js';

// Which replica answered, and the cached values it sees.
export async function GET() {
  await connection();
  return Response.json({ host: os.hostname(), useCache: await useCacheValue(), legacy: await legacyValue() });
}
