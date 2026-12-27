import { Suspense } from 'react';

import { connection } from 'next/server';

async function Slow({ ms }) {
  await connection();
  await new Promise((resolve) => setTimeout(resolve, ms));
  return <p id={`slow-${ms}`}>arrived after {ms} ms</p>;
}

// A prerendered shell (Partial Prerendering) with two streamed parts.
export default function Stream() {
  return (
    <main>
      <h1 id="shell">Shell</h1>
      <Suspense fallback={<p>waiting 1</p>}>
        <Slow ms={1000} />
      </Suspense>
      <Suspense fallback={<p>waiting 2</p>}>
        <Slow ms={2500} />
      </Suspense>
    </main>
  );
}
