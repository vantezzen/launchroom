import type { Metadata } from 'next';
import Link from 'next/link';
import { ArrowLeft } from 'lucide-react';
import { ProductionTraffic } from '@/components/marketing/reasons';
import { Container } from '@/components/marketing/section';
import { ClosingInstall, JsonLd } from '@/components/marketing/seo-page';
import { appName, siteUrl } from '@/lib/shared';

const title = '234 million requests in 30 days on a €12 server';
const summary =
    'At vantezzen, I deploy dozens of projects with launchroom, with one server specifically for analytics. During a recent viral moment, it received 234 million requests in 30 days. This case study shows how launchroom handled it and how I kept it running.';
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
                            launchroom grew out of hosting my own projects. I used other tools for that before, and the
                            parts that caused me trouble there are the parts launchroom takes care of today. Important
                            for me was, that launchroom can work great on multi-server setups, but still have amazing
                            performance on just a single server, too.
                        </p>

                        <h2>The server</h2>
                        <p>
                            I run eight different projects on one shared VPS 1000 G12 from netcup, which costs less than
                            €12 a month. It has 4 cores and 8 GB of memory.
                            <br />
                            There is no second server, but it backs up to CloudFlare R2, so I can instantly deploy a new
                            server from that if anything fails. For me, the analytics services don't need to be rock
                            solid reliable - otherwise I'd add a second server here to improve availability.
                        </p>

                        <h2>What runs on it</h2>
                        <p>Most of the traffic comes from Umami Analytics and GlitchTip:</p>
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
                            Umami and GlitchTip are open source. Every page view on a site that uses our Umami also
                            sends a request to the analytics server, and so does every error an app reports to
                            GlitchTip. These requests are small, but they arrive around the clock.
                            <br />
                            The remaining projects running here are mostly some smaller, personal websites and tools.
                        </p>

                        <h2>The traffic</h2>
                        <p>
                            Start of December 2026, one of my sites went viral on TikTok. Between 28 November and 27
                            December 2026 the server received 234 million requests. That is about 90 a second on
                            average, and up to 13 million on a single day. In the 30 days before, it was about 740,000
                            requests in total.
                        </p>
                        <p>
                            The jump has one cause: <a href="https://wrapped.vantezzen.io/">wrapped.vantezzen.io</a>{' '}
                            went viral on TikTok in early December, which uses this Umami and GlitchTip instance
                            internally.
                        </p>
                    </div>
                    <ProductionTraffic className="my-8" />
                    <div className="prose max-w-none text-[15.5px] leading-7">
                        <h2>How the server coped</h2>
                        <ul>
                            <li>
                                <strong>CPU:</strong> suprisingly idle, mostly between 42% and 64%. On the busiest days,
                                from 23 to 26 December, it peaked above 90% because of a larger change I did in the
                                database.
                            </li>
                            <li>
                                <strong>Memory:</strong> about 60% in use.
                            </li>
                            <li>
                                <strong>Disk:</strong> it filled up over the month, because Umami stores every visit. I
                                moved the Umami database to a separate disk using launchroom's Storage feature.
                            </li>
                        </ul>

                        <h2>Hosting with launchroom</h2>
                        <p>
                            Every request passes through launchroom before it reaches a project. launchroom holds the
                            certificates, checks the request with its{' '}
                            <Link href="/docs/security/web-firewall">web firewall</Link> and sends it on to the right
                            app. In these 30 days the firewall blocked 67,000 requests.
                        </p>
                        <p>
                            Thanks to launchroom's <Link href="/features/analytics">Analytics</Link> feature, I could
                            always see exactly what being handled by the server currently.
                        </p>

                        <h2>Availability</h2>
                        <p>
                            If this server fails, all eight projects are offline until they run on another one. I accept
                            that for these analytics services, since the main pages work without them too. launchroom
                            can <Link href="/docs/servers/replace-a-server">replace a server</Link> from its backups,
                            and a shop that has to stay reachable can add{' '}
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
