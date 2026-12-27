import type { MetadataRoute } from 'next';

export const dynamic = 'force-static';

export default function manifest(): MetadataRoute.Manifest {
    return {
        name: 'launchroom',
        short_name: 'launchroom',
        description: 'The comfort of a cloud host, on your server. Free and open source.',
        start_url: '/',
        display: 'browser',
        background_color: '#ffffff',
        theme_color: '#171717',
        icons: [{ src: '/icon.svg', type: 'image/svg+xml', sizes: 'any' }],
    };
}
