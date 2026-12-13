import type { Metadata } from 'next';
import Link from 'next/link';
import { ArrowRight } from 'lucide-react';
import { FeedLink, PostImage, TagList } from '@/components/changelog/parts';
import { Container } from '@/components/marketing/section';
import { Screenshot } from '@/components/screenshot';
import { changelogFeedRoute, changelogRoute, formatPostDate, getPosts, groupByMonth, leadCrop } from '@/lib/changelog';
import { appName } from '@/lib/shared';

const description = 'New features and improvements in launchroom, with what they change for your projects and servers.';

export const metadata: Metadata = {
    title: 'Changelog',
    description,
    alternates: {
        canonical: changelogRoute,
        types: { 'application/rss+xml': [{ url: changelogFeedRoute, title: `${appName} changelog` }] },
    },
    openGraph: { title: `Changelog · ${appName}`, description, url: changelogRoute, images: ['/og.png'] },
};

export default function Page() {
    const months = groupByMonth(getPosts());

    return (
        <>
            <section aria-labelledby="changelog-title" className="pt-16 pb-10 sm:pt-24 sm:pb-14">
                <Container>
                    <div className="flex max-w-[760px] flex-col gap-5">
                        <p className="type-label text-muted-foreground">Changelog</p>
                        <h1 id="changelog-title" className="type-hero text-[clamp(2.25rem,5.5vw,3.75rem)] text-balance">
                            New in launchroom.
                        </h1>
                        <p className="max-w-[600px] text-lg leading-8 text-pretty text-muted-foreground">
                            What changed, what it does for your apps and servers, and where to read more. Subscribe to
                            the feed to get new posts in your reader.
                        </p>
                        <FeedLink placement="changelog" className="w-fit" />
                    </div>
                </Container>
            </section>

            <Container className="pb-24 sm:pb-32">
                <div className="flex flex-col gap-16">
                    {months.map((group) => (
                        <section key={group.key} aria-labelledby={`month-${group.key}`}>
                            <h2
                                id={`month-${group.key}`}
                                className="border-b border-border pb-3 type-label text-muted-foreground"
                            >
                                {group.month}
                            </h2>
                            <ol className="flex flex-col divide-y divide-border">
                                {group.posts.map((post) => (
                                    <li
                                        key={post.slug}
                                        className="grid gap-4 py-10 md:grid-cols-[200px_minmax(0,1fr)] md:gap-12"
                                    >
                                        <div className="flex flex-col gap-3">
                                            <time dateTime={post.date} className="text-sm text-muted-foreground">
                                                {formatPostDate(post.date)}
                                            </time>
                                            <TagList tags={post.tags} className="hidden md:flex" />
                                        </div>
                                        <article className="flex max-w-[720px] flex-col gap-3">
                                            <h3 className="type-title text-balance text-foreground">
                                                <Link
                                                    href={post.url}
                                                    className="underline decoration-transparent underline-offset-4 transition-colors duration-150 hover:decoration-border-strong"
                                                >
                                                    {post.title}
                                                </Link>
                                            </h3>
                                            <p className="text-[15px] leading-7 text-pretty text-muted-foreground">
                                                {post.summary}
                                            </p>
                                            <TagList tags={post.tags} className="md:hidden" />
                                            {post.screenshot || post.image ? (
                                                <Link href={post.url} tabIndex={-1} aria-hidden="true" className="mt-3">
                                                    {post.screenshot ? (
                                                        <Screenshot
                                                            id={post.screenshot}
                                                            alt=""
                                                            caption={false}
                                                            crop={leadCrop(post.screenshot)}
                                                            sizes="(min-width: 1024px) 720px, 100vw"
                                                        />
                                                    ) : post.image ? (
                                                        <PostImage
                                                            src={post.image}
                                                            alt=""
                                                            sizes="(min-width: 1024px) 720px, 100vw"
                                                        />
                                                    ) : null}
                                                </Link>
                                            ) : null}
                                            <Link
                                                href={post.url}
                                                className="group mt-1 inline-flex w-fit items-center gap-1.5 text-sm font-medium text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                            >
                                                Read the post
                                                <span className="sr-only">: {post.title}</span>
                                                <ArrowRight
                                                    className="size-3.5 transition-transform duration-150 group-hover:translate-x-0.5"
                                                    aria-hidden="true"
                                                />
                                            </Link>
                                        </article>
                                    </li>
                                ))}
                            </ol>
                        </section>
                    ))}
                </div>
            </Container>
        </>
    );
}
