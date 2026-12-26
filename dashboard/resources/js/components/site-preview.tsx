import { Lock } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@/lib/utils';

type Preview = App.Data.SitePreviews.SitePreviewData;

export type SitePreviewState = 'picture' | 'icon' | 'nothing' | 'waiting';

/**
 * Which of the four states a preview is in (D166): a picture (a capture or
 * the page's og:image), the page's icon and title, nothing found, or
 * waiting (not taken yet, or still being taken).
 */
export function sitePreviewState(
    preview: Preview | null | undefined,
): SitePreviewState {
    if (!preview || preview.pending) {
        return 'waiting';
    }

    if (
        preview.imageUrl &&
        (preview.source === 'capture' || preview.source === 'og_image')
    ) {
        return 'picture';
    }

    if (preview.source === 'icon' || preview.title || preview.iconUrl) {
        return 'icon';
    }

    return 'nothing';
}

/**
 * The picture of a deployment's home page (D166, docs/08 §13) in a quiet
 * browser frame that names the address. Four states: a capture or the
 * page's og:image, its icon and title, "No preview" (nothing found, or
 * protected and never fetched), and waiting, a static frame without
 * shimmer. `variant="card"` fills a 150 px card stage; `variant="page"`
 * keeps the 16:10 viewport for the deployment page. Pictures are served by
 * the dashboard after the same check as the deployment, never by the site.
 */
export function SitePreview({
    preview,
    host,
    variant = 'card',
    className,
}: {
    preview: Preview | null | undefined;
    /** The address to name while there is no preview yet. */
    host?: string | null;
    variant?: 'card' | 'page';
    className?: string;
}) {
    const [failed, setFailed] = useState<string | null>(null);
    let state = sitePreviewState(preview);

    if (state === 'picture' && failed === preview?.imageUrl) {
        state = preview?.title || preview?.iconUrl ? 'icon' : 'nothing';
    }

    const address = preview?.host ?? host ?? null;
    const label =
        state === 'picture' ? `Preview of ${address ?? 'the site'}` : undefined;

    return (
        <figure
            role={state === 'picture' ? 'img' : undefined}
            aria-label={label}
            data-state={state}
            className={cn(
                'flex min-w-0 flex-col overflow-hidden border bg-card',
                variant === 'card'
                    ? 'absolute inset-x-4 top-4 -bottom-px rounded-t-[10px] border-b-0'
                    : 'aspect-[16/10] w-full rounded-[10px]',
                className,
            )}
        >
            <div
                aria-hidden={state === 'picture'}
                className="flex h-6 shrink-0 items-center gap-2 border-b bg-(--recessed) px-2.5"
            >
                <span aria-hidden="true" className="flex gap-1">
                    <span className="size-1.5 rounded-full bg-(--border-strong)" />
                    <span className="size-1.5 rounded-full bg-(--border-strong)" />
                    <span className="size-1.5 rounded-full bg-(--border-strong)" />
                </span>
                {address && (
                    <span className="min-w-0 flex-1 truncate text-center type-mono-small text-[11px] leading-none text-muted-foreground">
                        {address}
                    </span>
                )}
                <span aria-hidden="true" className="w-[26px]" />
            </div>
            <div className="relative min-h-0 flex-1">
                {state === 'picture' && preview?.imageUrl && (
                    <img
                        src={preview.imageUrl}
                        alt=""
                        width={preview.width ?? undefined}
                        height={preview.height ?? undefined}
                        decoding="async"
                        loading="lazy"
                        draggable={false}
                        onError={() => setFailed(preview.imageUrl)}
                        className={cn(
                            'absolute inset-0 size-full object-cover',
                            preview.source === 'capture'
                                ? 'object-top'
                                : 'object-center',
                        )}
                    />
                )}
                {state === 'icon' && (
                    <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 px-4 text-center">
                        {preview?.iconUrl && failed !== preview.iconUrl ? (
                            <span className="inline-flex size-10 items-center justify-center overflow-hidden rounded-[10px] border bg-card p-1.5">
                                <img
                                    src={preview.iconUrl}
                                    alt=""
                                    width={28}
                                    height={28}
                                    decoding="async"
                                    draggable={false}
                                    onError={() => setFailed(preview.iconUrl)}
                                    className="size-full object-contain"
                                />
                            </span>
                        ) : null}
                        {preview?.title && (
                            <span className="line-clamp-2 max-w-full type-small font-medium break-words">
                                {preview.title}
                            </span>
                        )}
                    </div>
                )}
                {state === 'nothing' && (
                    <div className="absolute inset-0 flex items-center justify-center gap-1.5 px-4 type-small text-muted-foreground">
                        {preview?.reason === 'protected' && (
                            <Lock aria-hidden="true" className="size-3.5" />
                        )}
                        {preview?.reason === 'protected'
                            ? 'Protected, no preview'
                            : 'No preview'}
                    </div>
                )}
                {state === 'waiting' && (
                    <div className="absolute inset-0 flex flex-col gap-2 p-4">
                        <span className="h-2 w-1/3 rounded-full bg-(--recessed)" />
                        <span className="h-2 w-2/3 rounded-full bg-(--recessed)" />
                        <span className="h-2 w-1/2 rounded-full bg-(--recessed)" />
                        <span className="mt-auto type-small text-muted-foreground">
                            {preview?.pending
                                ? 'Taking a picture of the site'
                                : 'Preview appears once it’s live'}
                        </span>
                    </div>
                )}
            </div>
        </figure>
    );
}
