import { createGetUrl } from 'fumadocs-core/source';

export const appName = 'launchroom';
export const siteUrl = 'https://launchroom.vantezzen.io';
export const tagline = 'The comfort of a cloud host. On your server.';
export const description =
    'launchroom is a free, open-source, self-hosted PaaS for one server or several. Deploy from git, add databases and previews, and join more servers with one command.';

export const docsRoute = '/docs';
export const docsContentRoute = '/llms.mdx/docs';

export const gitConfig = {
    user: 'vantezzen',
    repo: 'launchroom',
    branch: 'main',
};
export const githubUrl = `https://github.com/${gitConfig.user}/${gitConfig.repo}`;
export const licenseUrl = `${githubUrl}/blob/${gitConfig.branch}/LICENSE`;

export const installCommand = 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh';

/**
 * The demo video slot (components/marketing/demo-video.tsx). Empty: the section
 * is not rendered at all. Set it to an .mp4/.webm URL (or a file in public/) to
 * show the video, e.g. '/video/home-server-joins.mp4' (or set
 * NEXT_PUBLIC_LR_DEMO_VIDEO_URL at build time).
 */
const demoVideoUrl = process.env.NEXT_PUBLIC_LR_DEMO_VIDEO_URL ?? '';
export const demoVideo: { src: string; poster?: string; title: string } | null = demoVideoUrl
    ? { src: demoVideoUrl, title: 'A server at home joins launchroom and takes its first build' }
    : null;

/** The one minute overview on YouTube: the button under the landing page's hero opens it. */
export const overviewVideo = {
    id: 'cVQtflGI1pM',
    title: 'launchroom in one minute',
    poster: '/video/overview.jpg',
    length: '1 min',
};

/** The full walkthrough on YouTube: the landing page and the docs start page show it. */
export const tutorialVideo = {
    id: '73LkaA3ZYMk',
    title: 'launchroom walkthrough',
    poster: '/video/tutorial.jpg',
    length: '20 min',
};

const getContentUrl = createGetUrl(docsContentRoute);

export function getPageMarkdownUrl(page: { slugs: string[]; locale?: string }) {
    const segments = [...page.slugs, 'content.md'];

    return { segments, url: getContentUrl(segments, page.locale) };
}
