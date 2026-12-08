import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { ClosingInstall, RelatedGrid, SeoLandingPage } from '@/components/marketing/seo-page';
import { Container, Section } from '@/components/marketing/section';
import { seoFamily } from '@/lib/seo';
import type { SeoFamily } from '@/lib/seo/types';
import type { Placement } from '@/lib/analytics';

/*
 * The route files of each family (app/(home)/<family>/page.tsx and
 * [slug]/page.tsx) are one line each and call these, so all families get the
 * same metadata, static params and layout.
 */

export function familyStaticParams(family: SeoFamily) {
    return seoFamily(family).pages.map((p) => ({ slug: p.slug }));
}

export function familyPageMetadata(family: SeoFamily, slug: string): Metadata {
    const info = seoFamily(family);
    const page = info.pages.find((p) => p.slug === slug);
    if (!page) return {};
    const path = `${info.path}/${page.slug}`;
    return {
        title: page.metaTitle,
        description: page.metaDescription,
        alternates: { canonical: path },
        openGraph: { title: page.metaTitle, description: page.metaDescription, url: path },
    };
}

export function FamilyPage({ family, slug }: { family: SeoFamily; slug: string }) {
    const info = seoFamily(family);
    const page = info.pages.find((p) => p.slug === slug);
    if (!page) notFound();
    return <SeoLandingPage page={page} family={info} />;
}

export function familyHubMetadata(family: SeoFamily): Metadata {
    const info = seoFamily(family);
    return {
        title: info.title,
        description: info.hubDescription,
        alternates: { canonical: info.path },
    };
}

export function FamilyHub({ family }: { family: SeoFamily }) {
    const info = seoFamily(family);
    return (
        <>
            <section aria-labelledby="hub-title" className="pt-16 pb-4 sm:pt-24">
                <Container>
                    <div className="flex max-w-[760px] flex-col gap-5">
                        <h1 id="hub-title" className="type-hero text-[clamp(2.25rem,5.5vw,3.75rem)] text-balance">
                            {info.title}
                        </h1>
                        <p className="max-w-[640px] text-lg leading-8 text-pretty text-muted-foreground">
                            {info.hubDescription}
                        </p>
                    </div>
                </Container>
            </section>
            <Section labelledBy="hub-title" className="pt-8 sm:pt-10">
                <RelatedGrid pages={info.pages} family={info} />
            </Section>
            <ClosingInstall placement={family as Placement} />
        </>
    );
}
