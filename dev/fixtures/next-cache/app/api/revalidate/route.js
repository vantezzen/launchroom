import os from 'node:os';

import { revalidateTag } from 'next/cache';
import { connection } from 'next/server';

// Expires the 'stamp' tag now, on whichever replica answers.
export async function POST() {
  await connection();
  revalidateTag('stamp', { expire: 0 });
  return Response.json({ ok: true, host: os.hostname() });
}
