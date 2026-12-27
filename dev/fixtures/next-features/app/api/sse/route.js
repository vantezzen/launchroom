import { connection } from 'next/server';

// Five events, 300 ms apart.
export async function GET() {
  await connection();
  const enc = new TextEncoder();
  const body = new ReadableStream({
    async start(controller) {
      for (let i = 0; i < 5; i++) {
        controller.enqueue(enc.encode(`data: ${i}\n\n`));
        await new Promise((resolve) => setTimeout(resolve, 300));
      }
      controller.close();
    },
  });
  return new Response(body, { headers: { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-cache' } });
}
