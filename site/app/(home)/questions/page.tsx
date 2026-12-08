import type { Metadata } from 'next';
import Link from 'next/link';
import { ArrowRight } from 'lucide-react';
import { ClosingInstall, JsonLd, Text } from '@/components/marketing/seo-page';
import { Container, Section } from '@/components/marketing/section';
import { seoUpdated } from '@/lib/seo';
import { questionGroups } from '@/lib/seo/questions';
import { siteUrl } from '@/lib/shared';

export const metadata: Metadata = {
    title: 'Questions about deploying on your own server',
    description:
        'Answers on self-hosted alternatives to Vercel, Heroku and Coolify, running Next.js and Laravel on a VPS, previews, backups, imports and what launchroom is.',
    alternates: { canonical: '/questions' },
};

export default function Page() {
    const all = questionGroups.flatMap((g) => g.questions);
    return (
        <>
            <JsonLd
                data={{
                    '@context': 'https://schema.org',
                    '@type': 'FAQPage',
                    url: `${siteUrl}/questions`,
                    mainEntity: all.map((q) => ({
                        '@type': 'Question',
                        name: q.q,
                        acceptedAnswer: { '@type': 'Answer', text: q.a.join(' ').replace(/`/g, '') },
                    })),
                }}
            />
            <section aria-labelledby="questions-title" className="pt-16 pb-4 sm:pt-24">
                <Container>
                    <div className="flex max-w-[760px] flex-col gap-5">
                        <p className="type-label text-muted-foreground">Questions</p>
                        <h1 id="questions-title" className="type-hero text-[clamp(2.25rem,5.5vw,3.75rem)] text-balance">
                            Deploying on your own server, answered.
                        </h1>
                        <p className="max-w-[640px] text-lg leading-8 text-pretty text-muted-foreground">
                            Short answers to what people ask when they leave a hosting platform or look for a
                            self-hosted one. Each links to the page with the details. Updated {seoUpdated}.
                        </p>
                    </div>
                </Container>
            </section>
            <Section labelledBy="questions-title" className="pt-8 sm:pt-10">
                <div className="grid gap-12 lg:grid-cols-[220px_minmax(0,1fr)]">
                    <nav aria-label="Topics" className="hidden lg:block">
                        <ul className="sticky top-24 flex flex-col gap-2 text-sm">
                            {questionGroups.map((g, i) => (
                                <li key={g.title}>
                                    <a href={`#topic-${i}`} className="text-muted-foreground hover:text-foreground">
                                        {g.title}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </nav>
                    <div className="flex max-w-[760px] flex-col gap-14">
                        {questionGroups.map((g, i) => (
                            <section key={g.title} aria-labelledby={`topic-${i}`} className="flex flex-col gap-4">
                                <h2 id={`topic-${i}`} className="type-section scroll-mt-24">
                                    {g.title}
                                </h2>
                                {g.questions.map((q) => (
                                    <article
                                        key={q.id}
                                        id={q.id}
                                        className="scroll-mt-24 rounded-card border border-border bg-card p-5 shadow-card"
                                    >
                                        <h3 className="type-heading">
                                            <a href={`#${q.id}`} className="hover:underline">
                                                {q.q}
                                            </a>
                                        </h3>
                                        <div className="mt-3 flex flex-col gap-3 leading-7 text-muted-foreground">
                                            {q.a.map((p) => (
                                                <p key={p}>
                                                    <Text>{p}</Text>
                                                </p>
                                            ))}
                                        </div>
                                        <ul className="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm">
                                            {q.links.map((l) => (
                                                <li key={l.href}>
                                                    <Link
                                                        href={l.href}
                                                        className="inline-flex items-center gap-1 font-medium hover:underline"
                                                    >
                                                        {l.label}
                                                        <ArrowRight className="size-3.5" aria-hidden="true" />
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                    </article>
                                ))}
                            </section>
                        ))}
                    </div>
                </div>
            </Section>
            <ClosingInstall placement="questions" />
        </>
    );
}
