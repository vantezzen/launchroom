import type { Metadata } from 'next';
import { appName } from '@/lib/shared';

/**
 * Title, description, canonical URL and link preview of a /features page. A
 * page's `openGraph` replaces the root layout's, so the image is set again.
 */
export function featureMetadata(path: string, title: string, description: string): Metadata {
    return {
        title,
        description,
        alternates: { canonical: path },
        openGraph: { type: 'website', siteName: appName, title, description, url: path, images: ['/og.png'] },
        twitter: { card: 'summary_large_image', title, description, images: ['/og.png'] },
    };
}
