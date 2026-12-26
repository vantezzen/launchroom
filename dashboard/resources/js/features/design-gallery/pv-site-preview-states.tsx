import type { ReactNode } from 'react';
import { ObjectCard } from '@/components/cards/object-card';
import { SitePreview } from '@/components/site-preview';

/**
 * D166: site previews. The picture in each state, on a project card stage
 * and at deployment page size (`variant="page"`, for the deployment page
 * and the live view). Sample pictures are drawn SVGs; real ones come from
 * the dashboard's preview route.
 */

export const title = 'Site previews';

type Preview = App.Data.SitePreviews.SitePreviewData;

const page = (accent: string, heading: string): string =>
    `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
        `<svg xmlns="http://www.w3.org/2000/svg" width="1440" height="900" viewBox="0 0 1440 900"><rect width="1440" height="900" fill="#fafaf9"/><rect width="1440" height="72" fill="#fff"/><circle cx="72" cy="36" r="14" fill="${accent}"/><rect x="100" y="28" width="120" height="16" rx="8" fill="#1c1917"/><rect x="980" y="28" width="80" height="16" rx="8" fill="#a8a29e"/><rect x="1080" y="28" width="80" height="16" rx="8" fill="#a8a29e"/><rect x="1200" y="20" width="168" height="32" rx="16" fill="${accent}"/><text x="120" y="300" font-family="Georgia,serif" font-size="88" fill="#1c1917">${heading}</text><rect x="120" y="360" width="620" height="20" rx="10" fill="#a8a29e"/><rect x="120" y="396" width="520" height="20" rx="10" fill="#d6d3d1"/><rect x="120" y="470" width="200" height="56" rx="28" fill="${accent}"/><rect x="820" y="180" width="500" height="560" rx="24" fill="${accent}" opacity="0.18"/><rect x="880" y="240" width="380" height="440" rx="16" fill="${accent}" opacity="0.35"/></svg>`,
    )}`;

const og = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="630" viewBox="0 0 1200 630"><rect width="1200" height="630" fill="#0f172a"/><text x="80" y="300" font-family="Helvetica,Arial,sans-serif" font-size="72" font-weight="700" fill="#f8fafc">Acme Docs</text><text x="80" y="380" font-family="Helvetica,Arial,sans-serif" font-size="36" fill="#94a3b8">Guides and API reference</text></svg>',
)}`;

const icon = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#16a34a"/><path d="M20 34l8 8 16-18" stroke="#fff" stroke-width="6" fill="none" stroke-linecap="round"/></svg>',
)}`;

const base: Preview = {
    pending: false,
    source: null,
    host: 'shop.example.com',
    imageUrl: null,
    width: null,
    height: null,
    iconUrl: null,
    title: null,
    reason: null,
    takenAt: new Date().toISOString(),
};

const STATES: { label: string; preview: Preview | null; host?: string }[] = [
    {
        label: 'Captured',
        preview: {
            ...base,
            source: 'capture',
            imageUrl: page('#ea580c', 'Fresh coffee'),
            width: 2880,
            height: 1800,
            title: 'Shop | Fresh coffee, roasted weekly',
        },
    },
    {
        label: 'The page’s og:image',
        preview: {
            ...base,
            host: 'docs.acme.dev',
            source: 'og_image',
            imageUrl: og,
            width: 1200,
            height: 630,
            reason: 'small',
        },
    },
    {
        label: 'Icon and title',
        preview: {
            ...base,
            host: 'status.acme.dev',
            source: 'icon',
            iconUrl: icon,
            title: 'Acme status',
            reason: 'busy',
        },
    },
    {
        label: 'Nothing found',
        preview: { ...base, host: 'api.acme.dev', reason: 'unreachable' },
    },
    {
        label: 'Protected (never fetched)',
        preview: { ...base, host: 'staging.acme.dev', reason: 'protected' },
    },
    {
        label: 'Being taken',
        preview: { ...base, pending: true, takenAt: null },
    },
    {
        label: 'Not live yet',
        preview: null,
        host: 'new-app.acme.dev',
    },
];

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

export default function PvSitePreviewStates() {
    return (
        <div className="flex flex-col gap-10">
            <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                {STATES.map(({ label, preview, host }) => (
                    <State key={label} label={label}>
                        <ObjectCard
                            title={preview?.title ?? 'Shop'}
                            media={
                                <SitePreview preview={preview} host={host} />
                            }
                        >
                            <p className="type-mono-small text-muted-foreground">
                                {preview?.host ?? host}
                            </p>
                        </ObjectCard>
                    </State>
                ))}
            </div>
            <div className="grid gap-6 lg:grid-cols-2">
                <State label="Deployment page: captured">
                    <SitePreview preview={STATES[0].preview} variant="page" />
                </State>
                <State label="Deployment page: icon and title">
                    <SitePreview preview={STATES[2].preview} variant="page" />
                </State>
            </div>
        </div>
    );
}
