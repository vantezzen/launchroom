// Vercel's cron convention: the platform requests the path with
// `Authorization: Bearer $CRON_SECRET`. Each run is logged so the import e2e
// sees that the app got the request (and whether the secret matched).
export const dynamic = 'force-dynamic';

export async function GET(request, { params }) {
  const { name } = await params;
  const secret = process.env.CRON_SECRET;
  const authorized = Boolean(secret) && request.headers.get('authorization') === `Bearer ${secret}`;

  console.log(`cron ${name} requested, authorized=${authorized}`);

  if (!authorized) {
    return Response.json({ ok: false, name }, { status: 401 });
  }

  return Response.json({ ok: true, name, at: new Date().toISOString() });
}
