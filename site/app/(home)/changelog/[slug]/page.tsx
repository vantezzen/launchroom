import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import { getChangelogMDXComponents } from '@/components/changelog/mdx';
import { FeedLink, PostImage, TagList } from '@/components/changelog/parts';
import { Container } from '@/components/marketing/section';
import { Screenshot } from '@/components/screenshot';
import { ClosingInstall, JsonLd } from '@/components/marketing/seo-page';
import { changelogFeedRoute, changelogRoute, formatPostDate, getPost, getPosts, postShareImage } from '@/lib/changelog';
import { cn } from '@/lib/cn';
import { appName, siteUrl } from '@/lib/shared';

export function generateStaticParams() {
    return getPosts().map((post) => ({ slug: post.slug }));
}

export const dynamicParams = false;

export async function generateMetadata(props: PageProps<'/changelog/[slug]'>): Promise<Metadata> {
    const { slug } = await props.params;
    const post = getPost(slug);
    if (!post) notFound();
    const image = postShareImage(post);
    return {
        title: post.title,
        description: post.summary,
        alternates: {
            canonical: post.url,
            types: { 'application/rss+xml': [{ url: changelogFeedRoute, title: `${appName} changelog` }] },
        },
        openGraph: {
            type: 'article',
            title: post.title,
            description: post.summary,
            url: post.url,
            publishedTime: post.date,
            tags: post.tags,
            images: [image],
        },
        twitter: { card: 'summary_large_image', images: [image.url] },
    };
}

export default async function Page(props: PageProps<'/changelog/[slug]'>) {
    const { slug } = await props.params;
    const posts = getPosts();
    const index = posts.findIndex((p) => p.slug === slug);
    const post = posts[index];
    if (!post) notFound();
    const newer = posts[index - 1];
    const older = posts[index + 1];
    const MDX = post.body;

    return (
        <>
            <JsonLd
                data={{
                    '@context': 'https://schema.org',
                    '@type': 'BlogPosting',
                    headline: post.title,
                    description: post.summary,
                    datePublished: post.date,
                    url: `${siteUrl}${post.url}`,
                    image: `${siteUrl}${postShareImage(post).url}`,
                    author: { '@type': post.author ? 'Person' : 'Organization', name: post.author ?? appName },
                    publisher: { '@type': 'Organization', name: appName, url: siteUrl },
                }}
            />
            <Container className="pt-10 sm:pt-14">
                <article className="mx-auto max-w-[720px]">
                    <Link
                        href={changelogRoute}
                        className="group inline-flex items-center gap-1.5 text-sm text-muted-foreground transition-colors duration-150 hover:text-foreground"
                    >
                        <ArrowLeft
                            className="size-3.5 transition-transform duration-150 group-hover:-translate-x-0.5"
                            aria-hidden="true"
                        />
                        Changelog
                    </Link>

                    <header className="mt-10 flex flex-col gap-5">
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <time dateTime={post.date} className="text-sm text-muted-foreground">
                                {formatPostDate(post.date)}
                            </time>
                            <TagList tags={post.tags} />
                        </div>
                        <h1 className="text-[clamp(2rem,4.6vw,3rem)] leading-[1.08] font-semibold tracking-[-0.04em] text-balance text-foreground">
                            {post.title}
                        </h1>
                        <p className="type-lead text-pretty text-muted-foreground">{post.summary}</p>
                        {post.author ? <p className="text-sm text-muted-foreground">By {post.author}</p> : null}
                    </header>

                    {post.screenshot ? (
                        <div className="mt-10">
                            <Screenshot id={post.screenshot} preload sizes="(min-width: 768px) 720px, 100vw" />
                        </div>
                    ) : post.image && post.imageAlt ? (
                        <div className="mt-10">
                            <PostImage
                                src={post.image}
                                alt={post.imageAlt}
                                sizes="(min-width: 768px) 720px, 100vw"
                                preload
                            />
                        </div>
                    ) : null}

                    <div className="prose mt-10 max-w-none text-[15.5px] leading-7">
                        <MDX components={getChangelogMDXComponents()} />
                    </div>

                    <div className="mt-14 flex flex-wrap items-center justify-between gap-4 border-t border-border pt-6">
                        <Link
                            href={changelogRoute}
                            className="text-sm text-muted-foreground transition-colors duration-150 hover:text-foreground"
                        >
                            All posts
                        </Link>
                        <FeedLink placement="changelog" />
                    </div>

                    {newer || older ? (
                        <nav aria-label="More posts" className="mt-8 grid gap-3 sm:grid-cols-2">
                            {older ? <PostNav post={older} direction="older" /> : <span className="hidden sm:block" />}
                            {newer ? <PostNav post={newer} direction="newer" /> : null}
                        </nav>
                    ) : null}
                </article>
            </Container>
            <ClosingInstall placement="changelog" />
        </>
    );
}

function PostNav({
    post,
    direction,
}: {
    post: { url: string; title: string; date: string };
    direction: 'older' | 'newer';
}) {
    const Icon = direction === 'older' ? ArrowLeft : ArrowRight;
    return (
        <Link
            href={post.url}
            rel={direction === 'older' ? 'prev' : 'next'}
            className={cn(
                'group flex flex-col gap-1.5 rounded-card border border-border bg-card p-4 shadow-card transition-colors duration-150 hover:border-border-strong',
                direction === 'newer' && 'sm:items-end sm:text-right',
            )}
        >
            <span className="inline-flex items-center gap-1.5 text-[13px] text-muted-foreground">
                {direction === 'older' ? <Icon className="size-3.5" aria-hidden="true" /> : null}
                {direction === 'older' ? 'Older' : 'Newer'}
                {direction === 'newer' ? <Icon className="size-3.5" aria-hidden="true" /> : null}
            </span>
            <span className="text-sm font-medium text-balance text-foreground">{post.title}</span>
        </Link>
    );
}
