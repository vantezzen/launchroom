import { siteLlmsFull } from '@/lib/seo/llms';
import { docsLlms } from '@/lib/source';

export const revalidate = false;

/** The site's own pages first (docs/21 §8), then the docs. */
export async function GET() {
    return new Response(`${siteLlmsFull()}\n\n# Docs\n\n${await docsLlms.full()}`);
}
