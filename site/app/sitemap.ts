import type { MetadataRoute } from 'next';
import { featurePages } from '@/lib/features';
import { seoFamilies } from '@/lib/seo';
import { siteUrl } from '@/lib/shared';
import { source } from '@/lib/source';

export const dynamic = 'force-static';

export default function sitemap(): MetadataRoute.Sitemap {
    const guides = [
        '/cost-calculator',
        '/questions',
        ...seoFamilies.flatMap((f) => [f.path, ...f.pages.map((p) => `${f.path}/${p.slug}`)]),
    ];
    const pages = ['/', ...featurePages.map((f) => f.href), ...guides, ...source.getPages().map((p) => p.url)];
    return pages.map((path) => ({
        url: `${siteUrl}${path === '/' ? '' : path}`,
        changeFrequency: 'weekly',
        priority: path === '/' ? 1 : path.startsWith('/features') || guides.includes(path) ? 0.8 : 0.6,
    }));
}
