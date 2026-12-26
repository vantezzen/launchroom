import { cn } from '@/lib/utils';

/**
 * The live moment's check (D166, design-system §8): a green disc whose tick
 * draws once in 240 ms when it mounts (`draw`), or stands drawn. Nothing
 * loops; with reduced motion it is drawn at once. Decorative: the words
 * next to it say "live".
 */
export function LiveCheck({
    draw = true,
    className,
}: {
    draw?: boolean;
    className?: string;
}) {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 16 16"
            className={cn('size-4 shrink-0 text-status-ok', className)}
        >
            <circle cx="8" cy="8" r="8" fill="currentColor" />
            <path
                d="M4.75 8.25 7 10.5l4.25-4.75"
                pathLength={1}
                fill="none"
                stroke="var(--card)"
                strokeWidth={1.75}
                strokeLinecap="round"
                strokeLinejoin="round"
                className={draw ? 'animate-check-draw' : undefined}
            />
        </svg>
    );
}
