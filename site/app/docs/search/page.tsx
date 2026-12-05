import Link from 'next/link';
import type { Metadata } from 'next';
import { DocsBody, DocsDescription, DocsPage, DocsTitle } from 'fumadocs-ui/layouts/docs/page';
import { docsSearch } from '@/lib/search';

export const metadata: Metadata = {
    title: 'Search the docs',
    robots: { index: false },
};

/**
 * /docs/search?q=…: the docs' search results as a page. The dashboard's
 * ⌘K opens it when nothing in launchroom matches ("Search the docs for …").
 */
export default async function SearchPage(props: { searchParams: Promise<{ q?: string | string[] }> }) {
    const raw = (await props.searchParams).q;
    const query = (Array.isArray(raw) ? raw[0] : raw)?.trim().slice(0, 200) ?? '';
    const results = query === '' ? [] : await docsSearch.search(query);
    const pages = results.filter((result) => result.type === 'page').slice(0, 20);
    const sections = results.filter((result) => result.type !== 'page').slice(0, 20);

    return (
        <DocsPage>
            <DocsTitle>Search the docs</DocsTitle>
            <DocsDescription className="mb-0">
                {query === ''
                    ? 'Type what you are looking for.'
                    : results.length === 0
                      ? `Nothing in the docs matches “${query}”. Try fewer or other words.`
                      : `Results for “${query}”.`}
            </DocsDescription>
            <DocsBody>
                <form action="/docs/search" className="not-prose mb-8 flex gap-2">
                    <input
                        name="q"
                        defaultValue={query}
                        aria-label="Search the docs"
                        className="flex-1 rounded-lg border bg-fd-background px-3 py-2 text-sm"
                    />
                    <button
                        type="submit"
                        className="rounded-lg bg-fd-primary px-3 py-2 text-sm font-medium text-fd-primary-foreground"
                    >
                        Search
                    </button>
                </form>
                {[...pages, ...sections].length > 0 && (
                    <ul className="not-prose flex flex-col divide-y rounded-lg border">
                        {[...pages, ...sections].map((result) => (
                            <li key={result.id}>
                                <Link href={result.url} className="flex flex-col gap-0.5 px-4 py-3 hover:bg-fd-accent">
                                    <span className="text-sm font-medium">{result.content}</span>
                                    {result.breadcrumbs && result.breadcrumbs.length > 0 && (
                                        <span className="text-xs text-fd-muted-foreground">
                                            {result.breadcrumbs.join(' / ')}
                                        </span>
                                    )}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </DocsBody>
        </DocsPage>
    );
}
