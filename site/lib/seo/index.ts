import { alternativePages } from './alternatives';
import { deployPages } from './deploy';
import { migratePages } from './migrate';
import { selfHostPages } from './self-host';
import type { SeoFamily, SeoFamilyInfo } from './types';

/** When the facts on the search pages were last checked; shown on every page and in llms.txt. */
export const seoUpdated = 'December 2026';

/** The search landing page families (docs/21 §8), in the order the footer and sitemap list them. */
export const seoFamilies: SeoFamilyInfo[] = [
    {
        family: 'alternatives',
        path: '/alternatives',
        title: 'launchroom compared',
        navLabel: 'Compare',
        hubDescription:
            'How launchroom compares with other deploy platforms and self-hosted panels, including where they are the better pick.',
        pages: alternativePages,
    },
    {
        family: 'migrate',
        path: '/migrate',
        title: 'Move to your own server',
        navLabel: 'Migrate',
        hubDescription:
            'Import whole projects from another platform into launchroom: apps, databases, variables and domains. Your old setup keeps serving until you switch DNS.',
        pages: migratePages,
    },
    {
        family: 'deploy',
        path: '/deploy',
        title: 'Deploy your framework',
        navLabel: 'Frameworks',
        hubDescription:
            'launchroom detects your framework and builds it without a Dockerfile. See what it sets up for each one.',
        pages: deployPages,
    },
    {
        family: 'self-host',
        path: '/self-host',
        title: 'Self-host open-source apps',
        navLabel: 'Self-host apps',
        hubDescription:
            'Run open-source apps on your own server from a template, with HTTPS, backups and updates handled by launchroom.',
        pages: selfHostPages,
    },
];

export function seoFamily(family: SeoFamily): SeoFamilyInfo {
    const info = seoFamilies.find((f) => f.family === family);
    if (!info) throw new Error(`Unknown family ${family}`);
    return info;
}
