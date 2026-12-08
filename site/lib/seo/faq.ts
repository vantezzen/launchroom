import type { SeoFamily, SeoPage } from './types';

/**
 * Questions added to every search page's FAQ (docs/21 §8), phrased the way
 * people ask a search engine or an AI assistant and answered in the first
 * sentence. They go after the page's own questions and into its FAQ JSON-LD.
 */

export const whatIsLaunchroom =
    'launchroom is a free, open-source deploy platform under the MIT license that you install on your own Linux server. It deploys apps from git without a Dockerfile, runs databases with daily backups to your own S3 storage, gives every pull request a preview and puts a web firewall in front of public apps.';

const selfHostedTools = ['Coolify', 'Dokploy', 'CapRover', 'Dokku', 'Kamal'];

function familyQuestion(family: SeoFamily, page: SeoPage): { q: string; a: string } | null {
    switch (family) {
        case 'alternatives': {
            const others = selfHostedTools.filter((t) => t !== page.label).slice(0, 4);
            const list = `${others.slice(0, -1).join(', ')} and ${others.at(-1)}`;
            return {
                q: `What are open-source alternatives to ${page.label}?`,
                a: `launchroom is one: ${whatIsLaunchroom.replace(/^launchroom is /, '')} Other self-hosted options include ${list}. The comparison pages list where each one fits.`,
            };
        }
        case 'migrate': {
            if (!page.label.startsWith('From ')) return null;
            const from = page.label.replace(/^From /, '');
            return {
                q: `How do I move from ${from} to my own server?`,
                a: `Install launchroom on a Linux server with one command and start an import from ${from} in the dashboard. launchroom shows a plan of what comes across, creates the projects, copies the data and deploys. The steps above show each one.`,
            };
        }
        case 'deploy':
            return {
                q: `How do I host ${page.label} on my own server?`,
                a: `Install launchroom on a Linux server with one command, connect your repository and press Deploy. launchroom builds ${page.label} without a Dockerfile, gives it an HTTPS address and deploys every push, with a preview for every pull request.`,
            };
        case 'self-host':
            return {
                q: `How do I self-host ${page.label}?`,
                a: `Install launchroom on a Linux server with one command, open New project, choose All templates and pick ${page.label}. launchroom creates its services, an HTTPS address and daily backups once backup storage is connected, and offers updates with a backup first.`,
            };
    }
}

/** The page's own questions, then the generated ones, skipping any the page already asks. */
export function pageFaq(family: SeoFamily, page: SeoPage): Array<{ q: string; a: string }> {
    const asked = new Set(page.faq.map((f) => f.q.toLowerCase()));
    const extra = [familyQuestion(family, page), { q: 'What is launchroom?', a: whatIsLaunchroom }].filter(
        (f): f is { q: string; a: string } => f !== null && !asked.has(f.q.toLowerCase()),
    );
    return [...page.faq, ...extra];
}
