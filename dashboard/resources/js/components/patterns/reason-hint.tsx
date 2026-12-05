import { Link } from '@inertiajs/react';
import { Info } from 'lucide-react';
import { cloneElement, isValidElement, useId } from 'react';
import type { ReactElement, ReactNode } from 'react';
import { cn } from '@/lib/utils';

type ReasonHintProps = {
    /** The action (one button or link), disabled by the caller while `reason` is set. */
    children: ReactElement<{ 'aria-describedby'?: string }>;
    /** Why the action can't run now, in one short sentence. Nothing shows while it's empty. */
    reason?: ReactNode;
    /** The way out, after the reason: "Add a server". */
    fix?: { label: string; href: string };
    /** `end` for right-aligned footers: the reason sits left of the action. */
    align?: 'start' | 'end';
    className?: string;
};

/**
 * A disabled action says why beside it (design-system §13.3), never in a
 * tooltip only or far above: "Create and deploy" and next to it "This team
 * has no server yet. Add a server". The action stays in place, so the
 * layout doesn't jump when the reason goes away. The reason describes the
 * action for screen readers (`aria-describedby`).
 *
 *     <ReasonHint reason={noServer && 'This team has no server yet.'} fix={{ label: 'Add a server', href }}>
 *         <Button disabled={noServer}>Create and deploy</Button>
 *     </ReasonHint>
 */
export function ReasonHint({
    children,
    reason,
    fix,
    align = 'start',
    className,
}: ReasonHintProps) {
    const id = useId();
    const shown =
        reason !== undefined &&
        reason !== null &&
        reason !== false &&
        reason !== '';
    const action =
        shown && isValidElement(children)
            ? cloneElement(children, { 'aria-describedby': id })
            : children;

    return (
        <div
            className={cn(
                'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2',
                align === 'end' && 'justify-end',
                className,
            )}
        >
            <span className={cn('shrink-0', align === 'end' && 'sm:order-2')}>
                {action}
            </span>
            {shown && (
                <p
                    id={id}
                    className={cn(
                        'flex min-w-0 items-start gap-1.5 type-small text-muted-foreground',
                        align === 'end' && 'sm:order-1 sm:text-right',
                    )}
                >
                    <Info
                        aria-hidden="true"
                        className="mt-px size-3.5 shrink-0 text-faint"
                    />
                    <span className="min-w-0">
                        {reason}
                        {fix && (
                            <>
                                {' '}
                                <Link
                                    href={fix.href}
                                    className="font-medium text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                >
                                    {fix.label}
                                </Link>
                            </>
                        )}
                    </span>
                </p>
            )}
        </div>
    );
}
