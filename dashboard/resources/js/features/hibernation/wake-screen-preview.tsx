import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

export type WakeScreenState = 'waking' | 'slow' | 'refused';

const TEXT: Record<WakeScreenState, { title: string; body: string }> = {
    waking: {
        title: 'This app is waking up',
        body: 'It was hibernating while nobody used it. The page opens by itself in a few seconds.',
    },
    slow: {
        title: 'This app is waking up',
        body: 'Still starting. Larger apps can take up to a minute.',
    },
    refused: {
        title: 'This app can’t start right now',
        body: 'Its server is short on memory. Try again in a few minutes.',
    },
};

/**
 * The wake screen visitors see (docs/24 §6.5), drawn with the same
 * layout and words as the edge's page: the mark, the title, one line, the
 * host they opened and a moving bar. Only the host is variable; nothing
 * about the app, project or server shows. The edge serves the real page;
 * this is its picture in the settings.
 */
export function WakeScreen({
    host,
    state = 'waking',
    className,
}: {
    host: string;
    state?: WakeScreenState;
    className?: string;
}) {
    const text = TEXT[state];

    return (
        <div
            className={cn(
                'flex items-center justify-center bg-background px-4 py-12 text-foreground',
                className,
            )}
        >
            <div className="flex w-full max-w-[420px] flex-col">
                <div className="mb-10 flex items-center gap-2 text-[15px] font-semibold tracking-[-0.01em]">
                    <AppLogoIcon className="size-6" />
                    launchroom
                </div>
                <h3 className="mb-2 text-2xl leading-[30px] font-semibold tracking-[-0.02em] text-balance">
                    {text.title}
                </h3>
                <p className="type-body text-muted-foreground">{text.body}</p>
                <div className="mt-6 rounded-lg border bg-recessed px-3 py-2.5 font-mono text-[13px] [overflow-wrap:anywhere]">
                    {host}
                </div>
                {state === 'refused' ? (
                    <span className="mt-6 inline-flex h-8 w-fit items-center rounded-md border bg-background px-3 type-label">
                        Try again
                    </span>
                ) : (
                    <div className="relative mt-6 h-0.5 overflow-hidden rounded-[1px] bg-border">
                        <i className="absolute inset-y-0 left-0 w-[30%] bg-foreground motion-safe:animate-[wake-bar_1.6s_cubic-bezier(.4,0,.2,1)_infinite] motion-reduce:w-full motion-reduce:opacity-35" />
                    </div>
                )}
            </div>
        </div>
    );
}

/**
 * A small browser window showing the wake screen: the media of the "On,
 * with a wake screen" choice. Scaled from the real layout, so it stays a
 * faithful picture.
 */
export function WakeScreenThumbnail({
    host,
    className,
}: {
    host: string;
    className?: string;
}) {
    return (
        <BrowserFrame host={host} className={className}>
            <div className="pointer-events-none absolute top-0 left-0 w-[600px] origin-top-left scale-[0.29]">
                <WakeScreen host={host} className="h-[372px] py-0" />
            </div>
        </BrowserFrame>
    );
}

/**
 * A small browser window whose page is still loading: the media of "On,
 * requests wait" (the visitor's browser waits for the app).
 */
export function WaitingThumbnail({
    host,
    className,
}: {
    host: string;
    className?: string;
}) {
    return (
        <BrowserFrame host={host} loading className={className}>
            <div className="absolute inset-x-0 top-0 h-px overflow-hidden">
                <i className="absolute inset-y-0 left-0 w-[30%] bg-foreground/60 motion-safe:animate-[wake-bar_1.6s_cubic-bezier(.4,0,.2,1)_infinite] motion-reduce:w-full motion-reduce:opacity-35" />
            </div>
            <div className="flex h-full flex-col items-center justify-center gap-2">
                <span className="size-4 rounded-full border-[1.5px] border-border-strong border-t-foreground/70 motion-safe:animate-spin" />
                <span className="h-1 w-14 rounded-full bg-recessed" />
            </div>
        </BrowserFrame>
    );
}

/** A small browser window with the app's page: the media of "Off". */
export function AwakeThumbnail({
    host,
    className,
}: {
    host: string;
    className?: string;
}) {
    return (
        <BrowserFrame host={host} className={className}>
            <div className="flex flex-col gap-1.5 p-3">
                <span className="h-1.5 w-10 rounded-full bg-foreground/70" />
                <span className="h-1 w-24 rounded-full bg-border-strong" />
                <span className="h-1 w-20 rounded-full bg-border-strong" />
                <div className="mt-1.5 grid grid-cols-3 gap-1.5">
                    <span className="h-6 rounded-sm bg-recessed" />
                    <span className="h-6 rounded-sm bg-recessed" />
                    <span className="h-6 rounded-sm bg-recessed" />
                </div>
            </div>
        </BrowserFrame>
    );
}

function BrowserFrame({
    host,
    loading = false,
    className,
    children,
}: {
    host: string;
    loading?: boolean;
    className?: string;
    children: React.ReactNode;
}) {
    return (
        <div
            aria-hidden="true"
            className={cn(
                'flex h-[132px] w-[174px] flex-col overflow-hidden rounded-lg border bg-background shadow-card',
                className,
            )}
        >
            <div className="flex h-5 shrink-0 items-center gap-1.5 border-b bg-recessed px-2">
                <span className="flex gap-[3px]">
                    <span className="size-[5px] rounded-full bg-border-strong" />
                    <span className="size-[5px] rounded-full bg-border-strong" />
                    <span className="size-[5px] rounded-full bg-border-strong" />
                </span>
                <span className="flex h-3 min-w-0 flex-1 items-center gap-1 rounded-sm bg-background px-1.5 font-mono text-[7px] leading-none text-muted-foreground">
                    {loading && (
                        <span className="size-[6px] shrink-0 rounded-full border border-muted-foreground border-t-transparent motion-safe:animate-spin" />
                    )}
                    <span className="truncate">{host}</span>
                </span>
            </div>
            <div className="relative min-h-0 flex-1">{children}</div>
        </div>
    );
}
