import Link from 'next/link';
import { ArrowRight, Check, Database, Globe, HardDrive, Clock, Cog, Box, Minus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Screenshot } from '@/components/screenshot';
import { ButtonLink } from '@/components/marketing/button';
import { CopyCommand } from '@/components/marketing/copy-command';
import { GitHubMark } from '@/components/marketing/github-mark';
import { ConnectMoment, JoinMoment } from '@/components/marketing/moments';
import { Container, Section, SectionHeading } from '@/components/marketing/section';
import { PullRequestPreview, ServerView } from '@/components/marketing/showcase';
import { YouTubeVideo } from '@/components/youtube-video';
import { eventAttributes, type Placement } from '@/lib/analytics';
import { cn } from '@/lib/cn';
import { seoUpdated } from '@/lib/seo';
import { pageFaq } from '@/lib/seo/faq';
import type { SeoFamilyInfo, SeoPage, SeoVisual, StackService } from '@/lib/seo/types';
import { githubUrl, installCommand, siteUrl, tutorialVideo } from '@/lib/shared';

/** Renders `backticks` as inline code; everything else is plain text. */
export function Text({ children }: { children: string }) {
    const parts = children.split('`');
    return (
        <>
            {parts.map((part, i) =>
                i % 2 === 1 ? (
                    <code
                        key={i}
                        className="rounded-[5px] border border-border bg-recessed px-1 py-px font-mono text-[0.9em]"
                    >
                        {part}
                    </code>
                ) : (
                    part
                ),
            )}
        </>
    );
}

export function JsonLd({ data }: { data: object }) {
    return (
        <script
            type="application/ld+json"
            // JSON.stringify output with `<` escaped can't close the script element.
            dangerouslySetInnerHTML={{ __html: JSON.stringify(data).replace(/</g, '\\u003c') }}
        />
    );
}

/** One search landing page: hero, visual, sections, comparison, steps, FAQ, related pages and the install. */
export function SeoLandingPage({ page, family }: { page: SeoPage; family: SeoFamilyInfo }) {
    const placement = family.family as Placement;
    const faq = pageFaq(family.family, page);
    const url = `${siteUrl}${family.path}/${page.slug}`;
    const related = (page.related?.length ? page.related : family.pages.map((p) => p.slug))
        .filter((slug) => slug !== page.slug)
        .map((slug) => family.pages.find((p) => p.slug === slug))
        .filter((p): p is SeoPage => Boolean(p))
        .slice(0, 6);

    return (
        <>
            <JsonLd
                data={{
                    '@context': 'https://schema.org',
                    '@graph': [
                        {
                            '@type': 'BreadcrumbList',
                            itemListElement: [
                                { '@type': 'ListItem', position: 1, name: 'launchroom', item: siteUrl },
                                {
                                    '@type': 'ListItem',
                                    position: 2,
                                    name: family.navLabel,
                                    item: `${siteUrl}${family.path}`,
                                },
                                { '@type': 'ListItem', position: 3, name: page.label, item: url },
                            ],
                        },
                        {
                            '@type': 'FAQPage',
                            mainEntity: faq.map((f) => ({
                                '@type': 'Question',
                                name: f.q,
                                acceptedAnswer: { '@type': 'Answer', text: f.a.replace(/`/g, '') },
                            })),
                        },
                    ],
                }}
            />

            <section aria-labelledby="seo-title" className="pt-14 pb-16 sm:pt-20">
                <Container>
                    <nav aria-label="Breadcrumb" className="mb-6 type-small text-muted-foreground">
                        <Link href={family.path} className="hover:text-foreground">
                            {family.navLabel}
                        </Link>
                        <span aria-hidden="true" className="mx-2">
                            /
                        </span>
                        <span className="text-foreground">{page.label}</span>
                    </nav>
                    <div className="flex max-w-[780px] flex-col gap-5">
                        <h1 id="seo-title" className="type-hero text-[clamp(2.25rem,5.5vw,3.75rem)] text-balance">
                            {page.title}
                        </h1>
                        <p className="max-w-[660px] text-lg leading-8 text-pretty text-muted-foreground">
                            <Text>{page.lead}</Text>
                        </p>
                        <CopyCommand
                            command={installCommand}
                            placement={placement}
                            className="mt-2 w-full max-w-[600px]"
                        />
                        <div className="flex flex-wrap items-center gap-3">
                            <ButtonLink
                                href="/docs/getting-started/install"
                                {...eventAttributes('cta-click', { target: 'install-guide', placement })}
                            >
                                Install guide
                            </ButtonLink>
                            <ButtonLink
                                href={githubUrl}
                                variant="secondary"
                                {...eventAttributes('github-click', { placement })}
                            >
                                <GitHubMark className="size-4" />
                                Star on GitHub
                            </ButtonLink>
                        </div>
                        <p className="type-small text-muted-foreground">
                            Free and open source under the MIT license. Runs on your own server. Updated {seoUpdated}.
                        </p>
                    </div>
                    <div className="mt-14">
                        <SeoVisualView visual={page.visual} />
                    </div>
                </Container>
            </section>

            {page.facts?.length ? (
                <Section tone="frame" labelledBy="facts-title">
                    <h2 id="facts-title" className="sr-only">
                        At a glance
                    </h2>
                    <dl className="grid gap-x-10 gap-y-8 sm:grid-cols-2 lg:grid-cols-3">
                        {page.facts.map((f) => (
                            <div key={f.title} className="flex flex-col gap-1.5 border-t border-border pt-5">
                                <dt className="type-heading">{f.title}</dt>
                                <dd className="text-[15px] leading-6 text-muted-foreground">
                                    <Text>{f.text}</Text>
                                </dd>
                            </div>
                        ))}
                    </dl>
                </Section>
            ) : null}

            <Section labelledBy={`section-0`}>
                <div className="mx-auto flex max-w-[760px] flex-col gap-14">
                    {page.sections.map((s, i) => (
                        <div key={s.title} className="flex flex-col gap-4">
                            <h2 id={`section-${i}`} className="type-title text-balance">
                                {s.title}
                            </h2>
                            {s.body?.map((p) => (
                                <p key={p} className="text-[16px] leading-7 text-pretty text-muted-foreground">
                                    <Text>{p}</Text>
                                </p>
                            ))}
                            {s.points?.length ? <Points points={s.points} /> : null}
                        </div>
                    ))}
                </div>
            </Section>

            {page.comparison ? (
                <Section tone="frame" labelledBy="compare-title">
                    <SectionHeading
                        id="compare-title"
                        label="Side by side"
                        title={`launchroom and ${page.comparison.them}`}
                    >
                        {page.comparison.note ? <Text>{page.comparison.note}</Text> : null}
                    </SectionHeading>
                    <Comparison them={page.comparison.them} rows={page.comparison.rows} />
                    {page.theyAreBetter?.length ? (
                        <div className="mt-10 max-w-[760px] rounded-card border border-border bg-card p-6 shadow-card">
                            <h3 className="type-heading">Where {page.comparison.them} is the better pick</h3>
                            <div className="mt-4">
                                <Points points={page.theyAreBetter} muted />
                            </div>
                        </div>
                    ) : null}
                </Section>
            ) : null}

            {page.steps ? (
                <Section tone={page.comparison ? 'plain' : 'frame'} labelledBy="steps-title">
                    <SectionHeading id="steps-title" title={page.steps.title} />
                    <ol className="mt-10 grid max-w-[860px] gap-4">
                        {page.steps.items.map((step, i) => (
                            <li
                                key={step.title}
                                className="grid grid-cols-[32px_minmax(0,1fr)] gap-4 rounded-card border border-border bg-card p-5 shadow-card"
                            >
                                <span className="flex size-8 items-center justify-center rounded-full border border-border-strong font-mono text-[13px]">
                                    {i + 1}
                                </span>
                                <div className="flex min-w-0 flex-col gap-2">
                                    <h3 className="type-heading">{step.title}</h3>
                                    <p className="text-[15px] leading-6 text-muted-foreground">
                                        <Text>{step.body}</Text>
                                    </p>
                                    {step.code ? (
                                        <pre className="mt-1 overflow-x-auto rounded-control border border-border bg-recessed px-4 py-3 font-mono text-[12.5px] leading-5">
                                            {step.code}
                                        </pre>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ol>
                </Section>
            ) : null}

            <Section tone={page.steps && !page.comparison ? 'plain' : 'frame'} labelledBy="faq-title">
                <div className="grid gap-12 lg:grid-cols-[minmax(0,4fr)_minmax(0,8fr)]">
                    <div className="flex flex-col gap-6">
                        <SectionHeading id="faq-title" label="FAQ" title="Questions and answers." />
                        {page.docs.length ? (
                            <ul className="flex flex-col gap-2">
                                {page.docs.map((d) => (
                                    <li key={d.href}>
                                        <Link
                                            href={d.href}
                                            {...eventAttributes('cta-click', { target: d.href, placement })}
                                            className="group inline-flex items-center gap-1.5 text-sm font-medium underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                        >
                                            {d.label}
                                            <ArrowRight
                                                className="size-3.5 transition-transform duration-150 group-hover:translate-x-0.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                    <div className="flex flex-col">
                        {faq.map((f) => (
                            <details key={f.q} className="group border-b border-border py-5 first:pt-0">
                                <summary className="flex cursor-pointer list-none items-center justify-between gap-6 text-[16px] font-medium [&::-webkit-details-marker]:hidden">
                                    {f.q}
                                    <span
                                        aria-hidden="true"
                                        className="text-xl leading-none text-muted-foreground transition-transform duration-150 group-open:rotate-45"
                                    >
                                        +
                                    </span>
                                </summary>
                                <p className="mt-3 max-w-[65ch] text-[15px] leading-7 text-muted-foreground">
                                    <Text>{f.a}</Text>
                                </p>
                            </details>
                        ))}
                    </div>
                </div>
            </Section>

            <Section labelledBy="walkthrough-title">
                <SectionHeading
                    id="walkthrough-title"
                    label="Walkthrough"
                    title="See launchroom from install to a running app."
                    align="center"
                >
                    A 20-minute recording on a fresh server, then through every part of the dashboard.
                </SectionHeading>
                <YouTubeVideo {...tutorialVideo} className="mx-auto mt-12 max-w-[960px]" />
            </Section>

            {related.length ? (
                <Section tone="frame" labelledBy="related-title">
                    <SectionHeading id="related-title" title={family.title} />
                    <RelatedGrid pages={related} family={family} />
                    <div className="mt-8">
                        <Link
                            href={family.path}
                            className="group inline-flex items-center gap-1.5 text-sm font-medium underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                        >
                            All of them
                            <ArrowRight className="size-3.5" aria-hidden="true" />
                        </Link>
                    </div>
                </Section>
            ) : null}

            <ClosingInstall placement={placement} />
        </>
    );
}

export function ClosingInstall({ placement }: { placement: Placement }) {
    return (
        <section aria-labelledby="install-title" className="py-20 sm:py-28">
            <Container className="flex flex-col items-center text-center">
                <h2 id="install-title" className="type-section max-w-[22ch] text-balance">
                    Install launchroom on your server with one command.
                </h2>
                <p className="mt-4 text-muted-foreground">Free, open source, no account needed.</p>
                <CopyCommand command={installCommand} placement={placement} className="mt-8 w-full max-w-[560px]" />
                <div className="mt-6 flex flex-wrap justify-center gap-3">
                    <ButtonLink
                        href="/docs/getting-started/get-a-server"
                        variant="secondary"
                        {...eventAttributes('cta-click', { target: 'get-a-server', placement })}
                    >
                        Get a server first
                    </ButtonLink>
                    <ButtonLink href={githubUrl} variant="ghost" {...eventAttributes('github-click', { placement })}>
                        <GitHubMark className="size-4" />
                        Star on GitHub
                    </ButtonLink>
                </div>
            </Container>
        </section>
    );
}

export function RelatedGrid({ pages, family }: { pages: SeoPage[]; family: SeoFamilyInfo }) {
    return (
        <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {pages.map((p) => (
                <li key={p.slug}>
                    <Link
                        href={`${family.path}/${p.slug}`}
                        className="group flex h-full flex-col gap-2 rounded-card border border-border bg-card p-5 shadow-card transition-colors duration-150 hover:border-border-strong"
                    >
                        <span className="type-heading">{p.label}</span>
                        <span className="line-clamp-2 text-sm text-muted-foreground">{p.metaDescription}</span>
                        <ArrowRight
                            className="mt-auto size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                            aria-hidden="true"
                        />
                    </Link>
                </li>
            ))}
        </ul>
    );
}

function Points({ points, muted = false }: { points: string[]; muted?: boolean }) {
    return (
        <ul
            className={cn(
                'flex flex-col gap-2.5 text-[15px] leading-6',
                muted ? 'text-muted-foreground' : 'text-foreground',
            )}
        >
            {points.map((p) => (
                <li key={p} className="flex gap-3">
                    <span aria-hidden="true" className="mt-[9px] size-1.5 shrink-0 rounded-full bg-foreground/40" />
                    <span>
                        <Text>{p}</Text>
                    </span>
                </li>
            ))}
        </ul>
    );
}

function Comparison({
    them,
    rows,
}: {
    them: string;
    rows: Array<{ topic: string; launchroom: string; them: string }>;
}) {
    return (
        <div className="mt-10 overflow-x-auto rounded-card border border-border bg-card shadow-card">
            <table className="w-full min-w-[640px] border-collapse text-left text-[14px] leading-6">
                <thead>
                    <tr className="border-b border-border">
                        <th scope="col" className="w-[24%] px-5 py-3 type-label font-medium text-muted-foreground">
                            <span className="sr-only">Topic</span>
                        </th>
                        <th scope="col" className="w-[38%] px-5 py-3 type-heading">
                            launchroom
                        </th>
                        <th scope="col" className="w-[38%] px-5 py-3 type-heading">
                            {them}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r) => (
                        <tr key={r.topic} className="border-b border-border align-top last:border-b-0">
                            <th scope="row" className="px-5 py-4 font-medium">
                                {r.topic}
                            </th>
                            <td className="px-5 py-4 text-foreground">
                                <Text>{r.launchroom}</Text>
                            </td>
                            <td className="px-5 py-4 text-muted-foreground">
                                <Text>{r.them}</Text>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function SeoVisualView({ visual }: { visual: SeoVisual }) {
    switch (visual.kind) {
        case 'screenshot':
            return (
                <div className="rounded-[20px] border border-border bg-frame p-1.5 shadow-float sm:p-2">
                    <div className="max-h-[min(80vh,720px)] overflow-hidden rounded-[14px]">
                        <Screenshot id={visual.id} caption={false} sizes="(min-width: 1200px) 1180px, 100vw" />
                    </div>
                </div>
            );
        case 'connect':
            return <ConnectMoment className="mx-auto max-w-[980px]" />;
        case 'join':
            return <JoinMoment className="mx-auto max-w-[980px]" />;
        case 'servers':
            return <ServerView className="mx-auto max-w-[1080px]" />;
        case 'preview':
            return (
                <div className="mx-auto max-w-[640px]">
                    <PullRequestPreview />
                </div>
            );
        case 'stack':
            return <StackCanvas services={visual.services} />;
    }
}

const stackIcons: Record<StackService['kind'], ReactNode> = {
    app: <Globe className="size-[18px]" />,
    image: <Box className="size-[18px]" />,
    database: <Database className="size-[18px]" />,
    worker: <Cog className="size-[18px]" />,
    cron: <Clock className="size-[18px]" />,
    bucket: <HardDrive className="size-[18px]" />,
};

/** A static canvas with the services a template creates, connected in a row. */
export function StackCanvas({ services, className }: { services: StackService[]; className?: string }) {
    const label = `A launchroom canvas with ${services.map((s) => `${s.name} (${s.subtitle})`).join(', ')}, connected to each other.`;
    return (
        <div
            role="img"
            aria-label={label}
            className={cn(
                'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float',
                className,
            )}
        >
            <div
                aria-hidden="true"
                className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px]"
            />
            <div
                aria-hidden="true"
                className={cn(
                    'relative mx-auto grid gap-y-10 p-6 sm:p-10',
                    services.length === 1 && 'max-w-[360px]',
                    services.length === 2 && 'max-w-[760px] md:grid-cols-2',
                    services.length >= 3 && 'md:grid-cols-3',
                )}
            >
                {services.map((s, i) => (
                    <div key={s.name} className="relative flex items-center md:px-6">
                        {i > 0 ? (
                            <span
                                className={cn(
                                    'absolute -top-10 left-1/2 h-10 w-[1.5px] -translate-x-1/2 bg-foreground/30',
                                    // On wide screens a line joins neighbours in a row; the first card of a row has none.
                                    i % Math.min(services.length, 3) === 0
                                        ? 'md:hidden'
                                        : 'md:top-1/2 md:-left-6 md:h-[1.5px] md:w-12 md:translate-x-0',
                                )}
                            />
                        ) : null}
                        <div className="w-full rounded-card border border-border bg-card shadow-card">
                            <div className="flex flex-col gap-3 p-4">
                                <div className="flex items-center gap-3">
                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border text-foreground">
                                        {stackIcons[s.kind]}
                                    </span>
                                    <span className="flex min-w-0 flex-col">
                                        <span className="truncate text-[14px] leading-5 font-semibold">{s.name}</span>
                                        <span className="truncate type-small text-muted-foreground">{s.subtitle}</span>
                                    </span>
                                </div>
                                <div className="flex flex-col gap-1.5 type-small">
                                    <span className="flex items-center gap-1.5">
                                        <span className="size-2 shrink-0 rounded-full bg-status-ok" />
                                        {s.kind === 'cron' ? 'Scheduled' : 'Running'}
                                    </span>
                                    {s.note ? (
                                        <span className="flex items-center gap-1.5 text-muted-foreground">
                                            <Check className="size-3.5" aria-hidden="true" />
                                            {s.note}
                                        </span>
                                    ) : (
                                        <span className="flex items-center gap-1.5 text-muted-foreground">
                                            <Minus className="size-3.5" aria-hidden="true" />
                                            Private network only
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
