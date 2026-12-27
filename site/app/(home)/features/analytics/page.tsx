import { EdgeReduction, regions, ShotFrame } from '@/components/marketing/insights';
import { ProductionTraffic } from '@/components/marketing/reasons';
import { FactGrid, FeatureFooter, FeatureHero, type FeatureFaq } from '@/components/marketing/feature-page';
import { FeatureRow, Section } from '@/components/marketing/section';
import { Screenshot } from '@/components/screenshot';
import { featureMetadata } from '@/lib/feature-metadata';

export const metadata = featureMetadata(
    '/features/analytics',
    'Web analytics without cookies or a script',
    'See requests, top pages, referrers and errors for every app on your server. No tracking script and no cookies. Metrics, logs and alerts included.',
);

const faq: FeatureFaq[] = [
    {
        q: 'How does it work without a script?',
        a: 'Every request passes through launchroom’s web server before it reaches your app. launchroom counts it there. Your pages don’t load anything extra, and ad blockers have nothing to block.',
        more: { href: '/docs/observability/analytics', text: 'Analytics' },
    },
    {
        q: 'Can I use it for a site that isn’t hosted with launchroom?',
        a: 'No. launchroom counts requests to the apps it runs. A site on another server needs to move to launchroom first.',
        more: { href: '/migrate', text: 'Move to launchroom' },
    },
    {
        q: 'Do I need a cookie banner?',
        a: 'launchroom’s analytics set no cookies and store no IP addresses. Whether you need a banner depends on what else your pages load and on the law in your country.',
    },
    {
        q: 'Which personal data is stored?',
        a: 'No IP addresses, no cookies, no full addresses with query strings and no browser details. launchroom keeps the path, the status, the site the visitor came from and whether it was a browser or a bot.',
        more: { href: '/docs/observability/analytics#privacy', text: 'Privacy' },
    },
    {
        q: 'Does it replace Google Analytics, Umami or Plausible?',
        a: 'It shows traffic, not people. There are no unique visitors, sessions, countries or custom events. If you need those, you can run Umami or Plausible on the same server.',
        more: { href: '/self-host/umami', text: 'Self-host Umami' },
    },
    {
        q: 'How long is the data kept?',
        a: 'Request counts for a year. Pages and referrers for 90 days. You can change how long pages and referrers are kept.',
    },
    {
        q: 'Do I still need Grafana?',
        a: 'Not for the load of your servers and apps, their logs and alerts. If you want your own metrics and dashboards, you can run Grafana as an app.',
        more: { href: '/self-host/grafana', text: 'Self-host Grafana' },
    },
];

export default function Page() {
    return (
        <>
            <FeatureHero
                label="Analytics and metrics"
                title="Web analytics without a tracking script."
                lead="launchroom hosts your sites and counts every request as it arrives. No script, no cookies, and nothing to add to your pages."
                docsHref="/docs/observability/analytics"
                framed={false}
                visual={
                    <ShotFrame
                        id="analytics-service"
                        region={regions.analyticsTop}
                        phoneRegion={regions.analyticsPhone}
                    />
                }
            />
            <Section tone="frame" labelledBy="privacy-title">
                <FeatureRow
                    id="privacy-title"
                    label="Privacy"
                    title="Only what you need to know."
                    visual={<EdgeReduction />}
                    points={['Counted on your own server', 'IDs in paths become :id', 'Bots are counted separately']}
                    more={{ href: '/docs/observability/analytics#privacy', text: 'What is stored' }}
                >
                    IP addresses, cookies and tracking parameters are removed before anything is counted. The
                    crossed-out parts are never stored.
                </FeatureRow>
            </Section>
            <Section labelledBy="paths-title">
                <FeatureRow
                    id="paths-title"
                    label="Traffic"
                    title="Top pages, referrers and errors."
                    wide
                    visual={
                        <ShotFrame
                            id="analytics-service"
                            region={regions.analyticsLists}
                            phoneRegion={{ x: 272, y: 800, width: 740, height: 510 }}
                        />
                    }
                    points={[
                        'Hour, day, week or month',
                        'For one app, a project or the whole team',
                        'Compared with the period before',
                    ]}
                    more={{ href: '/docs/observability/analytics', text: 'Analytics' }}
                >
                    See which pages people open, which sites send them and which pages return errors.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="own-title">
                <FeatureRow
                    id="own-title"
                    label="In production"
                    title="It counted 234 million requests for us."
                    reverse
                    visual={<ProductionTraffic />}
                    more={{ href: '/case-study', text: 'Read the case study' }}
                >
                    These are our own projects on one €12 server. The chart shows the numbers from launchroom’s
                    Analytics page.
                </FeatureRow>
            </Section>
            <Section labelledBy="metrics-title">
                <FeatureRow
                    id="metrics-title"
                    label="Metrics"
                    title="Response times and load for every app."
                    wide
                    visual={
                        <ShotFrame
                            id="metrics"
                            region={{ x: 272, y: 84, width: 1146, height: 916 }}
                            phoneRegion={{ x: 272, y: 84, width: 560, height: 500 }}
                        />
                    }
                    points={[
                        'Requests, errors, latency and bandwidth',
                        'CPU and memory for each app and copy',
                        'Also for every server',
                    ]}
                    more={{ href: '/docs/observability/metrics', text: 'Metrics' }}
                >
                    See how fast each app answers and how much CPU and memory it uses.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="logs-title">
                <FeatureRow
                    id="logs-title"
                    label="Logs"
                    title="One search for all logs."
                    wide
                    visual={
                        <ShotFrame
                            id="logs"
                            region={{ x: 258, y: 222, width: 1174, height: 540 }}
                            phoneRegion={{ x: 938, y: 222, width: 494, height: 540 }}
                        />
                    }
                    points={[
                        'Build and runtime logs, live or from the past',
                        'Filters for level, environment and deployment',
                        'You choose how long they are kept',
                    ]}
                    more={{ href: '/docs/observability/logs', text: 'Logs' }}
                >
                    Search every app at once and see the matching lines together.
                </FeatureRow>
            </Section>
            <Section labelledBy="facts-title">
                <h2 id="facts-title" className="sr-only">
                    Details
                </h2>
                <FactGrid
                    facts={[
                        {
                            title: 'Alerts',
                            text: 'Failed deploys, offline servers, full disks and failed backups. Most rules are on by default.',
                        },
                        { title: 'Where you are', text: 'Alerts go to email, Slack, Discord or a signed webhook.' },
                        {
                            title: 'Console',
                            text: 'Open a terminal in a running app from the browser. Sessions are listed in the audit log.',
                        },
                        {
                            title: 'Kept for months',
                            text: 'Request counts for a year, pages and referrers for 90 days.',
                        },
                        { title: 'API', text: 'Read the numbers with an API token.' },
                        { title: 'CLI', text: 'Follow logs from your terminal or CI.' },
                    ]}
                />
            </Section>
            <FeatureFooter current="/features/analytics" faq={faq} />
        </>
    );
}
