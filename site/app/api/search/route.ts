import { docsSearch } from '@/lib/search';

// fumadocs' search route: /api/search?query=…, which fumadocs-ui's default
// search dialog calls.
export const { GET } = docsSearch;
