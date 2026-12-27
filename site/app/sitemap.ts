import type { MetadataRoute } from 'next';
import { getPosts } from '@/lib/changelog';
import { featurePages } from '@/lib/features';
import { seoFamilies } from '@/lib/seo';
import { siteUrl } from '@/lib/shared';
import { source } from '@/lib/source';

export const dynamic = 'force-static';

export default function sitemap(): MetadataRoute.Sitemap {
    const guides = [
        '/case-study',
        '/cost-calculator',
        '/questions',
        ...seoFamilies.flatMap((f) => [f.path, ...f.pages.map((p) => `${f.path}/${p.slug}`)]),
    ];
    const pages = ['/', ...featurePages.map((f) => f.href), ...guides, ...source.getPages().map((p) => p.url)];
    const posts = getPosts();
    return [
        ...pages.map((path) => ({
            url: `${siteUrl}${path === '/' ? '' : path}`,
            changeFrequency: 'weekly' as const,
            priority: path === '/' ? 1 : path.startsWith('/features') || guides.includes(path) ? 0.8 : 0.6,
        })),
        {
            url: `${siteUrl}/changelog`,
            lastModified: posts[0]?.date,
            changeFrequency: 'weekly',
            priority: 0.7,
        },
        ...posts.map((post) => ({
            url: `${siteUrl}${post.url}`,
            lastModified: post.date,
            changeFrequency: 'yearly' as const,
            priority: 0.5,
        })),
    ];
}
