import { changelogFeedRoute, changelogRoute, getPosts, postDate } from '@/lib/changelog';
import { appName, siteUrl } from '@/lib/shared';

// Served as /changelog/rss.xml, prerendered at build time.
export const dynamic = 'force-static';

function escape(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&apos;');
}

export function GET() {
    const posts = getPosts();
    const items = posts
        .map((post) => {
            const url = `${siteUrl}${post.url}`;
            return [
                '    <item>',
                `      <title>${escape(post.title)}</title>`,
                `      <link>${url}</link>`,
                `      <guid isPermaLink="true">${url}</guid>`,
                `      <pubDate>${postDate(post.date).toUTCString()}</pubDate>`,
                `      <description>${escape(post.summary)}</description>`,
                ...post.tags.map((tag) => `      <category>${escape(tag)}</category>`),
                '    </item>',
            ].join('\n');
        })
        .join('\n');
    const latest = posts[0] ? postDate(posts[0].date).toUTCString() : new Date(0).toUTCString();

    const xml = `<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
  <channel>
    <title>${appName} changelog</title>
    <link>${siteUrl}${changelogRoute}</link>
    <description>New features and improvements in ${appName}.</description>
    <language>en</language>
    <lastBuildDate>${latest}</lastBuildDate>
    <atom:link href="${siteUrl}${changelogFeedRoute}" rel="self" type="application/rss+xml" />
${items}
  </channel>
</rss>
`;

    return new Response(xml, {
        headers: {
            'Content-Type': 'application/rss+xml; charset=utf-8',
            'Cache-Control': 'public, max-age=3600',
        },
    });
}
