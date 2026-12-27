import { after, connection } from 'next/server';

// Work after the response: logs when it starts and when it is done.
export async function GET(request) {
  await connection();
  const url = new URL(request.url);
  const ms = Math.min(Number(url.searchParams.get('ms') ?? 1000), 60_000);
  const id = (url.searchParams.get('id') ?? 'x').replace(/[^a-z0-9-]/gi, '').slice(0, 32);
  after(async () => {
    console.log(`after start ${id}`);
    await new Promise((resolve) => setTimeout(resolve, ms));
    console.log(`after done ${id}`);
  });
  return Response.json({ id, ms });
}
