import Link from 'next/link';
import { ArrowRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { ButtonLink } from './button';
import { CopyCommand } from './copy-command';
import { Container, MoreLink, Section, SectionHeading } from './section';
import { JsonLd } from './seo-page';
import { featurePages } from '@/lib/features';
import { installCommand, siteUrl } from '@/lib/shared';

export type FeatureFaq = { q: string; a: string; more?: { href: string; text: string } };

/** Shared frame for /features/* pages: hero, sections, facts, questions, next pages, install. */
export function FeatureHero({
    label,
    title,
    lead,
    docsHref,
    visual,
    framed = true,
}: {
    label: string;
    title: string;
    lead: ReactNode;
    docsHref: string;
    visual: ReactNode;
    /** Screenshots get a frame and a height cap; rebuilt components bring their own cards. */
    framed?: boolean;
}) {
    return (
        <section aria-labelledby="feature-title" className="pt-16 pb-16 sm:pt-24">
            <Container>
                <div className="flex max-w-[760px] flex-col gap-5">
                    <p className="type-label text-muted-foreground">{label}</p>
                    <h1 id="feature-title" className="type-hero text-[clamp(2.5rem,6vw,4rem)] text-balance">
                        {title}
                    </h1>
                    <p className="max-w-[640px] text-lg leading-8 text-pretty text-muted-foreground">{lead}</p>
                    <div className="flex flex-wrap gap-3 pt-2">
                        <ButtonLink href={docsHref}>Read the docs</ButtonLink>
                        <ButtonLink href="/docs/getting-started/install" variant="secondary">
                            Install launchroom
                        </ButtonLink>
                    </div>
                </div>
                {framed ? (
                    <div className="mt-14 rounded-[20px] border border-border bg-frame p-1.5 shadow-float sm:p-2">
                        <div className="max-h-[min(80vh,760px)] overflow-hidden rounded-[14px]">{visual}</div>
                    </div>
                ) : (
                    <div className="mt-14">{visual}</div>
                )}
            </Container>
        </section>
    );
}

export function FactGrid({ facts }: { facts: Array<{ title: string; text: string }> }) {
    return (
        <dl className="grid gap-x-10 gap-y-8 sm:grid-cols-2 lg:grid-cols-3">
            {facts.map((f) => (
                <div key={f.title} className="flex flex-col gap-1.5 border-t border-border pt-5">
                    <dt className="type-heading">{f.title}</dt>
                    <dd className="text-[15px] leading-6 text-muted-foreground">{f.text}</dd>
                </div>
            ))}
        </dl>
    );
}

export function FeatureFooter({ current, faq }: { current: string; faq: FeatureFaq[] }) {
    const page = featurePages.find((f) => f.href === current);
    const others = featurePages.filter((f) => f.href !== current);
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
                                { '@type': 'ListItem', position: 2, name: page?.title, item: `${siteUrl}${current}` },
                            ],
                        },
                        {
                            '@type': 'FAQPage',
                            mainEntity: faq.map((f) => ({
                                '@type': 'Question',
                                name: f.q,
                                acceptedAnswer: { '@type': 'Answer', text: f.a },
                            })),
                        },
                    ],
                }}
            />
            <Section labelledBy="faq-title">
                <div className="grid gap-12 lg:grid-cols-[minmax(0,4fr)_minmax(0,8fr)]">
                    <SectionHeading id="faq-title" title="Questions and answers." />
                    <div className="flex flex-col">
                        {faq.map((f, i) => (
                            <details key={f.q} open={i === 0} className="group border-b border-border py-5 first:pt-0">
                                <summary className="flex cursor-pointer list-none items-center justify-between gap-6 text-[16px] font-medium [&::-webkit-details-marker]:hidden">
                                    {f.q}
                                    <span
                                        aria-hidden="true"
                                        className="text-xl leading-none text-muted-foreground transition-transform duration-150 group-open:rotate-45"
                                    >
                                        +
                                    </span>
                                </summary>
                                <p className="mt-3 max-w-[65ch] text-[15px] leading-7 text-muted-foreground">{f.a}</p>
                                {f.more ? (
                                    <div className="mt-3">
                                        <MoreLink href={f.more.href}>{f.more.text}</MoreLink>
                                    </div>
                                ) : null}
                            </details>
                        ))}
                    </div>
                </div>
            </Section>
            <Section tone="frame" labelledBy="more-title">
                <SectionHeading id="more-title" title="More of launchroom" />
                <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    {others.map((f) => (
                        <li key={f.href}>
                            <Link
                                href={f.href}
                                className="group flex h-full flex-col gap-2 rounded-card border border-border bg-card p-5 shadow-card transition-colors duration-150 hover:border-border-strong"
                            >
                                <span className="type-heading">{f.title}</span>
                                <span className="text-sm text-muted-foreground">{f.summary}</span>
                                <ArrowRight
                                    className="mt-auto size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </Link>
                        </li>
                    ))}
                </ul>
            </Section>
            <section aria-labelledby="install-title" className="py-20 sm:py-28">
                <Container className="flex flex-col items-center text-center">
                    <h2 id="install-title" className="type-section text-balance">
                        Install it on your server with one command.
                    </h2>
                    <p className="mt-4 text-muted-foreground">
                        You need a Linux server, best with 2 CPU cores and 4 GB of memory.
                    </p>
                    <CopyCommand command={installCommand} placement="feature" className="mt-8 w-full max-w-[600px]" />
                    <div className="mt-6">
                        <MoreLink href="/docs/getting-started/get-a-server">Which server to rent</MoreLink>
                    </div>
                </Container>
            </section>
        </>
    );
}
