import { defineCollections } from 'fumadocs-mdx/macro';
import { z } from 'zod';
import screenshots from './screenshots.json';

/**
 * Changelog posts: content/changelog/<slug>.mdx (docs/21 §9). The frontmatter is
 * validated at build time, so a post with a typo in its date or tag fails the build.
 */

export const changelogTags = ['Deploy', 'Data', 'Security', 'Imports', 'Servers', 'Analytics', 'CLI'] as const;
export type ChangelogTag = (typeof changelogTags)[number];

const isoDate = /^\d{4}-\d{2}-\d{2}$/;

const changelog = defineCollections({
    type: 'doc',
    dir: 'content/changelog',
    schema: z
        .object({
            title: z.string().min(1).max(90),
            // YAML reads an unquoted 2026-12-07 as a Date; both forms end up as "YYYY-MM-DD".
            date: z.preprocess(
                (v) => (v instanceof Date ? v.toISOString().slice(0, 10) : v),
                z.string().regex(isoDate, 'date must be YYYY-MM-DD'),
            ),
            summary: z.string().min(1).max(300),
            /**
             * The lead image: a dashboard screenshot id from lib/screenshots.json (docs/21 §4).
             * Shown on the list (cut to 16:9 from the top) and in full above the post.
             */
            screenshot: z
                .string()
                .refine((id) => id in screenshots, 'screenshot must be an id from lib/screenshots.json')
                .optional(),
            /** Or a file in public/images/changelog/, when no screenshot fits; needs imageAlt. */
            image: z
                .string()
                .regex(
                    /^\/images\/changelog\/[a-z0-9-]+\.(webp|png|jpg)$/,
                    'image must be /images/changelog/<name>.webp|png|jpg',
                )
                .optional(),
            imageAlt: z.string().optional(),
            tags: z.array(z.enum(changelogTags)).default([]),
            author: z.string().optional(),
        })
        .refine((d) => !d.image || Boolean(d.imageAlt), { message: 'image needs imageAlt', path: ['imageAlt'] })
        .refine((d) => !(d.image && d.screenshot), { message: 'use either screenshot or image', path: ['image'] }),
});

export type ChangelogPost = (typeof changelog.entries)[number] & { slug: string; url: string };

export const changelogRoute = '/changelog';
export const changelogFeedRoute = '/changelog/rss.xml';

/** Every post, newest first; posts of the same day by title. */
export function getPosts(): ChangelogPost[] {
    return changelog.entries
        .map((entry) => {
            const slug = entry.info.path.replace(/\.mdx?$/, '');
            return Object.assign(entry, { slug, url: `${changelogRoute}/${slug}` });
        })
        .sort((a, b) => b.date.localeCompare(a.date) || a.title.localeCompare(b.title));
}

export function getPost(slug: string): ChangelogPost | undefined {
    return getPosts().find((p) => p.slug === slug);
}

/** The date in UTC, so a post never shows the day before on a server west of Greenwich. */
function utc(date: string): Date {
    return new Date(`${date}T00:00:00Z`);
}

export function formatPostDate(date: string): string {
    return utc(date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
}

export function formatMonth(date: string): string {
    return utc(date).toLocaleDateString('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' });
}

export function postDate(date: string): Date {
    return utc(date);
}

/** Posts grouped by month, in the order of `posts`. */
export function groupByMonth(posts: ChangelogPost[]): { month: string; key: string; posts: ChangelogPost[] }[] {
    const groups: { month: string; key: string; posts: ChangelogPost[] }[] = [];
    for (const post of posts) {
        const key = post.date.slice(0, 7);
        const last = groups.at(-1);
        if (last?.key === key) last.posts.push(post);
        else groups.push({ key, month: formatMonth(post.date), posts: [post] });
    }
    return groups;
}

type ScreenshotEntry = { light?: { width: number; height: number }; dark?: { width: number; height: number } };

/** The post's image for Open Graph and the feed: its own image, its screenshot's light capture, or the site's. */
export function postShareImage(post: ChangelogPost): { url: string; width?: number; height?: number; alt: string } {
    if (post.image) return { url: post.image, alt: post.imageAlt ?? post.title };
    if (post.screenshot) {
        const entry = (screenshots as Record<string, ScreenshotEntry & { alt: string }>)[post.screenshot];
        const theme = entry?.light ? 'light' : 'dark';
        const size = entry?.[theme];
        if (entry && size) {
            return { url: `/screenshots/${post.screenshot}-${theme}.webp`, ...size, alt: entry.alt };
        }
    }
    return { url: '/og.png', width: 1200, height: 630, alt: post.title };
}

/**
 * The list cuts a tall lead screenshot to 16:9 from the top; a wider one is shown
 * whole, as a cut would lose its sides.
 */
export function leadCrop(id: string): { aspect: string; x: number; y: number } | undefined {
    const entry = (screenshots as Record<string, ScreenshotEntry>)[id];
    const size = entry?.light ?? entry?.dark;
    if (!size || size.height / size.width <= 9 / 16) return undefined;
    return { aspect: '16 / 9', x: 50, y: 0 };
}
