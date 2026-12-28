import type { LucideIcon } from 'lucide-react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

/**
 * A word about a variable (Secret, from postgres, Generated) with its full
 * sentence as a tooltip. Saved variables and New project's draft share it.
 */
export function VariableTag({
    icon: Icon,
    label,
    title,
}: {
    icon: LucideIcon;
    label: string;
    title: string;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span
                    tabIndex={0}
                    className="inline-flex h-5 max-w-full shrink-0 items-center gap-1 rounded-md bg-hover px-1.5 type-small text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <Icon aria-hidden="true" className="size-3 shrink-0" />
                    <span className="truncate">{label}</span>
                    <span className="sr-only">: {title}</span>
                </span>
            </TooltipTrigger>
            <TooltipContent className="max-w-72">{title}</TooltipContent>
        </Tooltip>
    );
}
