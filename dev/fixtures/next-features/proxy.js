import { NextResponse } from 'next/server';

// The documented redirect and rewrite in proxy.js (middleware), and the address it sees.
export function proxy(request) {
  const { pathname, origin } = request.nextUrl;
  if (pathname === '/moved') return NextResponse.redirect(new URL('/cached', request.url));
  if (pathname === '/rewritten') return NextResponse.rewrite(new URL('/api/origin', request.url));
  return Response.json({ url: request.url, origin });
}

export const config = { matcher: ['/moved', '/rewritten', '/proxy-origin'] };
