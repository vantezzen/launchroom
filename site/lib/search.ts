import { source } from '@/lib/source';
import { createFromSource } from 'fumadocs-core/search/server';

// The docs' Orama index: /api/search answers fumadocs-ui's search dialog,
// /docs/search?q= renders the same results as a page (the dashboard's ⌘K
// links there for "Search the docs for …").
export const docsSearch = createFromSource(source, {
    // https://docs.orama.com/docs/orama-js/supported-languages
    language: 'english',
});
