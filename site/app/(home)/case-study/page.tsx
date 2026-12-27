import type { Metadata } from 'next';
import Link from 'next/link';
import { ArrowLeft } from 'lucide-react';
import { ProductionTraffic } from '@/components/marketing/reasons';
import { Container } from '@/components/marketing/section';
import { ClosingInstall, JsonLd } from '@/components/marketing/seo-page';
import { appName, siteUrl } from '@/lib/shared';

const title = '234 million requests in 30 days on a €12 server';
const summary =
    'At vantezzen, we deploy dozens of projects with launchroom. Eight of them share this VPS. This is what runs there, how much traffic it gets and what launchroom does for it.';
const date = '2026-12-27';

export const metadata: Metadata = {
    title,
    description: summary,
    alternates: { canonical: '/case-study' },
    openGraph: {
        type: 'article',
        title,
        description: summary,
        url: '/case-study',
        publishedTime: date,
        images: ['/og.png'],
    },
};

/*
 * Every number here is read from the Analytics and server pages of our own launchroom on
 * the date above. Change the date together with the numbers.
 */
export default function Page() {
    return (
        <>
            <JsonLd
                data={{
                    '@context': 'https://schema.org',
                    '@type': 'Article',
                    headline: title,
                    description: summary,
                    datePublished: date,
                    url: `${siteUrl}/case-study`,
                    author: { '@type': 'Organization', name: appName },
                    publisher: { '@type': 'Organization', name: appName, url: siteUrl },
                }}
            />
            <Container className="pt-10 sm:pt-14">
                <article className="mx-auto max-w-[720px]">
                    <Link
                        href="/"
                        className="group inline-flex items-center gap-1.5 text-sm text-muted-foreground transition-colors duration-150 hover:text-foreground"
                    >
                        <ArrowLeft
                            className="size-3.5 transition-transform duration-150 group-hover:-translate-x-0.5"
                            aria-hidden="true"
                        />
                        launchroom
                    </Link>
                    <header className="mt-10 flex flex-col gap-5">
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-muted-foreground">
                            <span>Case study</span>
                            <time dateTime={date}>27 December 2026</time>
                        </div>
                        <h1 className="text-[clamp(2rem,4.6vw,3rem)] leading-[1.08] font-semibold tracking-[-0.04em] text-balance text-foreground">
                            {title}
                        </h1>
                        <p className="type-lead text-pretty text-muted-foreground">{summary}</p>
                    </header>

                    <div className="prose mt-10 max-w-none text-[15.5px] leading-7">
                        <p>
                            launchroom grew out of hosting our own projects. We used other tools for that before, and
                            the parts that caused us trouble are the parts launchroom takes care of today. We use it
                            every day ourselves, so when something in it breaks, we notice it first.
                        </p>

                        <h2>The server</h2>
                        <p>
                            All eight projects share one VPS 1000 G12 from netcup, which costs us €12 a month. It has 4
                            cores and 8 GB of memory. There is no second server.
                        </p>

                        <h2>What runs on it</h2>
                        <p>Two of the projects receive almost all of the traffic:</p>
                        <table>
                            <thead>
                                <tr>
                                    <th>Project</th>
                                    <th>What it does</th>
                                    <th>Requests in 30 days</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Umami</td>
                                    <td>Counts visits on websites</td>
                                    <td>156.4 million</td>
                                </tr>
                                <tr>
                                    <td>GlitchTip</td>
                                    <td>Collects errors from apps</td>
                                    <td>76.9 million</td>
                                </tr>
                                <tr>
                                    <td>Six more</td>
                                    <td>Websites and tools</td>
                                    <td>0.7 million</td>
                                </tr>
                            </tbody>
                        </table>
                        <p>
                            Umami and GlitchTip are open source. Every page view on a site that uses our Umami is a
                            request to this server, and so is every error an app reports to GlitchTip. These requests
                            are small, but they arrive around the clock.
                        </p>

                        <h2>The traffic</h2>
                        <p>
                            Between 28 November and 27 December 2026 the server received 234 million requests. That is
                            about 90 a second on average, and up to 13 million on a single day. In the 30 days before,
                            it was about 740,000 requests in total.
                        </p>
                        <p>
                            The jump has one cause: <a href="https://wrapped.vantezzen.io/">wrapped.vantezzen.io</a>{' '}
                            went viral on TikTok in early December. The site counts its visits with our Umami, so its
                            visitors reached this server as analytics requests.
                        </p>
                    </div>
                    <ProductionTraffic className="my-8" />
                    <div className="prose max-w-none text-[15.5px] leading-7">
                        <h2>How the server coped</h2>
                        <ul>
                            <li>
                                <strong>CPU:</strong> mostly between 42% and 64%. On the busiest days, from 23 to 26
                                December, it peaked above 90%.
                            </li>
                            <li>
                                <strong>Memory:</strong> about 60% in use.
                            </li>
                            <li>
                                <strong>Disk:</strong> it filled up over the month, because Umami stores every visit. We
                                moved the Umami database to a separate disk.
                            </li>
                        </ul>

                        <h2>What launchroom does for these projects</h2>
                        <p>
                            Every request passes through launchroom before it reaches a project. launchroom holds the
                            certificates, checks the request with its{' '}
                            <Link href="/docs/security/web-firewall">web firewall</Link> and sends it on to the right
                            app. In these 30 days the firewall blocked 67,000 requests.
                        </p>
                        <p>
                            The numbers on this page come from the same place. launchroom counts requests where they
                            enter the server, so its <Link href="/features/analytics">Analytics</Link> page covers every
                            project without a tracking script in any of them.
                        </p>

                        <h2>What one server means</h2>
                        <p>
                            If this server fails, all eight projects are offline until they run on another one. We
                            accept that for our own projects. launchroom can{' '}
                            <Link href="/docs/servers/replace-a-server">replace a server</Link> from its backups, and a
                            shop that has to stay reachable can add{' '}
                            <Link href="/docs/servers/high-availability-ingress">more servers</Link> later without
                            starting over.
                        </p>
                    </div>
                </article>
            </Container>
            <ClosingInstall placement="closing" />
        </>
    );
}
