import { TriangleAlert } from 'lucide-react';
import { cn } from '@/lib/utils';

/** What a build plan warns about, one line each (a lockfile, functions that won't run). */
export function PlanWarnings({
    warnings,
    className,
}: {
    warnings: string[];
    className?: string;
}) {
    if (warnings.length === 0) {
        return null;
    }

    return (
        <ul className={cn('flex flex-col gap-2', className)}>
            {warnings.map((warning) => (
                <li key={warning} className="flex gap-2.5 type-small">
                    <TriangleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0 text-status-progress"
                    />
                    <span>
                        <span className="sr-only">Warning: </span>
                        {warning}
                    </span>
                </li>
            ))}
        </ul>
    );
}
