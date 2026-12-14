import { cacheTag, unstable_cache } from 'next/cache';

// A value that changes on every render, cached with 'use cache' (cacheHandlers).
export async function useCacheValue() {
  'use cache';
  cacheTag('stamp');
  return { value: crypto.randomUUID(), at: Date.now() };
}

// The same through unstable_cache (cacheHandler, the fetch cache kind).
export const legacyValue = unstable_cache(async () => ({ value: crypto.randomUUID(), at: Date.now() }), ['legacy-stamp'], { tags: ['stamp'] });
