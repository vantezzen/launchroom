import { NextResponse, connection } from 'next/server';

// The documented redirect in a route handler: it must reach the public address.
export async function GET(request) {
  await connection();
  return NextResponse.redirect(new URL('/cached', request.url));
}
