import Image from 'next/image';
import { Rss } from 'lucide-react';
import { eventAttributes, type Placement } from '@/lib/analytics';
import { changelogFeedRoute, type ChangelogTag } from '@/lib/changelog';
import { cn } from '@/lib/cn';

export function TagList({ tags, className }: { tags: readonly ChangelogTag[]; className?: string }) {
    if (tags.length === 0) return null;
    return (
        <ul aria-label="Topics" className={cn('flex flex-wrap gap-1.5', className)}>
            {tags.map((tag) => (
                <li
                    key={tag}
                    className="inline-flex h-6 items-center rounded-full border border-border px-2.5 text-[12px] text-muted-foreground"
                >
                    {tag}
                </li>
            ))}
        </ul>
    );
}

export function FeedLink({ placement, className }: { placement: Placement; className?: string }) {
    return (
        <a
            href={changelogFeedRoute}
            type="application/rss+xml"
            {...eventAttributes('feed-click', { placement })}
            className={cn(
                'inline-flex h-8 items-center gap-1.5 rounded-control border border-border-strong bg-background px-3 text-[13px] font-medium text-foreground transition-colors duration-150 hover:bg-hover',
                className,
            )}
        >
            <Rss className="size-3.5" aria-hidden="true" />
            RSS feed
        </a>
    );
}

/** A post's cover image, 16:9 in a card frame. */
export function PostImage({
    src,
    alt,
    sizes,
    preload = false,
}: {
    src: string;
    alt: string;
    sizes: string;
    preload?: boolean;
}) {
    return (
        <div className="relative aspect-video overflow-hidden rounded-card border border-border bg-recessed shadow-card">
            <Image src={src} alt={alt} fill sizes={sizes} preload={preload} className="object-cover" />
        </div>
    );
}
