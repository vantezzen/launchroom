'use client';
import { Play, X } from 'lucide-react';
import Image from 'next/image';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/cn';
import { overviewVideo } from '@/lib/shared';

/**
 * The landing page's one minute overview: a button under the hero opens it in a
 * dialog. The player loads from youtube-nocookie.com only when the dialog
 * opens, so a page view contacts no Google server.
 */
const OPEN_EVENT = 'launchroom:video';
type Video = { id: string; title: string };

function openVideo(video: Video) {
    window.dispatchEvent(new CustomEvent<Video>(OPEN_EVENT, { detail: video }));
}

export function OverviewButton({ className }: { className?: string }) {
    return (
        <button
            type="button"
            onClick={() => openVideo(overviewVideo)}
            className={cn(
                'group inline-flex cursor-pointer items-center gap-3 rounded-[12px] border border-border bg-card p-1.5 pr-4 text-left shadow-card transition-colors duration-150 hover:border-border-strong',
                className,
            )}
        >
            <span className="relative block aspect-video w-[88px] shrink-0 overflow-hidden rounded-[8px] bg-recessed">
                <Image src={overviewVideo.poster} alt="" fill sizes="88px" className="object-cover" />
                <span className="absolute inset-0 bg-black/15 transition-colors duration-150 group-hover:bg-black/25" />
                <span className="absolute top-1/2 left-1/2 flex size-7 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-white text-black shadow-float transition-transform duration-150 group-hover:scale-105">
                    <Play className="ml-0.5 size-3.5 fill-current" aria-hidden="true" />
                </span>
            </span>
            <span className="flex flex-col">
                <span className="text-[14px] font-medium text-foreground">{overviewVideo.title}</span>
                <span className="text-[13px] text-muted-foreground">Watch the overview</span>
            </span>
        </button>
    );
}

/** The player dialog that OverviewButton opens. */
export function VideoDialog() {
    const ref = useRef<HTMLDialogElement>(null);
    const [video, setVideo] = useState<Video | null>(null);

    useEffect(() => {
        const onOpen = (event: Event) => {
            setVideo((event as CustomEvent<Video>).detail);
            ref.current?.showModal();
        };
        window.addEventListener(OPEN_EVENT, onOpen);
        return () => window.removeEventListener(OPEN_EVENT, onOpen);
    }, []);

    return (
        <dialog
            ref={ref}
            onClose={() => setVideo(null)}
            onClick={(event) => {
                if (event.target === ref.current) {
                    ref.current.close();
                }
            }}
            aria-label={video?.title ?? 'Video'}
            className="m-auto w-[min(1100px,calc(100vw-32px))] overflow-visible bg-transparent p-0 backdrop:bg-black/70"
        >
            <div className="relative">
                <button
                    type="button"
                    onClick={() => ref.current?.close()}
                    className="absolute -top-11 right-0 flex size-9 cursor-pointer items-center justify-center rounded-full bg-white/10 text-white transition-colors duration-150 hover:bg-white/20"
                    aria-label="Close video"
                >
                    <X className="size-5" aria-hidden="true" />
                </button>
                <div className="aspect-video overflow-hidden rounded-sheet bg-black shadow-float">
                    {video && (
                        <iframe
                            className="size-full"
                            src={`https://www.youtube-nocookie.com/embed/${video.id}?autoplay=1&rel=0`}
                            title={video.title}
                            allow="autoplay; encrypted-media; fullscreen; picture-in-picture"
                            referrerPolicy="strict-origin-when-cross-origin"
                            allowFullScreen
                        />
                    )}
                </div>
            </div>
        </dialog>
    );
}
