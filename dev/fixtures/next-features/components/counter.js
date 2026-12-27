'use client';

import { useState } from 'react';

import { RELEASE } from '../lib/release.js';

export function Counter() {
  const [n, setN] = useState(0);
  return (
    <button id="counter" onClick={() => setN(n + 1)}>
      {RELEASE}: {n}
    </button>
  );
}
