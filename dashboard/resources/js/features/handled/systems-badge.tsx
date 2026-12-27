import { CircleCheck, TriangleAlert } from 'lucide-react';
import { forwardRef } from 'react';
import type { ComponentPropsWithoutRef } from 'react';
import { cn } from '@/lib/utils';
import type { SystemStatus } from './use-system-status';

/** "1 item needs attention", "3 items need attention". */
export function needsYouLabel(count: number): string {
    return count === 1
        ? '1 item needs attention'
        : `${count} items need attention`;
}

type BadgeProps = ComponentPropsWithoutRef<'button'> & {
    status: Pick<SystemStatus, 'state' | 'count'>;
};

/**
 * The systems badge (D167) at the right of the team top bar: "All systems
 * ok" with a check, or "2 items need attention" with the amber warning icon;
 * the icon's shape and the words carry the state, never colour alone. On
 * phones it is the icon (and the count). Opens System status.
 */
export const SystemsBadge = forwardRef<HTMLButtonElement, BadgeProps>(
    function SystemsBadge({ status, className, ...props }, ref) {
        const needs = status.state === 'needs_you';
        const label = needs ? needsYouLabel(status.count) : 'All systems ok';
        const Icon = needs ? TriangleAlert : CircleCheck;

        return (
            <button
                ref={ref}
                type="button"
                aria-haspopup="dialog"
                aria-label={`${label}. Open System status`}
                className={cn(
                    'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border bg-card pr-3 pl-2.5 type-label whitespace-nowrap transition-colors duration-fast hover:border-border-strong hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-none',
                    needs ? 'text-foreground' : 'text-muted-foreground',
                    // Phones: a 44 px target around the icon and the count.
                    'max-sm:h-11 max-sm:min-w-11 max-sm:justify-center max-sm:border-transparent max-sm:bg-transparent max-sm:px-2.5',
                    className,
                )}
                {...props}
            >
                <Icon
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0',
                        needs ? 'text-status-progress' : 'text-status-ok',
                    )}
                />
                <span aria-hidden="true" className="max-sm:hidden">
                    {label}
                </span>
                {needs && (
                    <span aria-hidden="true" className="tabular-nums sm:hidden">
                        {status.count}
                    </span>
                )}
            </button>
        );
    },
);
