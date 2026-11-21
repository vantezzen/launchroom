import { Moon } from 'lucide-react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { clockTime, stripSegments } from './hibernation';

/**
 * The last 24 hours of a hibernation group (docs/24 §13.4): awake spans
 * solid, hibernating spans hatched (the non-colour cue), with the hours
 * under it and a legend. Each span names its times on hover.
 */
export function HibernationStrip({
    history,
    className,
}: {
    history: App.Data.Hibernation.HibernationSpanData[];
    className?: string;
}) {
    const segments = stripSegments(history);

    if (segments.length === 0) {
        return null;
    }

    const asleep = segments.filter((segment) => segment.asleep).length;

    return (
        <div className={cn('flex flex-col gap-2', className)}>
            <div
                role="img"
                aria-label={`Last 24 hours: ${asleep === 0 ? 'awake the whole time' : `hibernated ${asleep === 1 ? 'once' : `${asleep} times`}`}`}
                className="relative h-2.5 overflow-hidden rounded-full bg-recessed"
            >
                {segments.map((segment) => (
                    <Tooltip key={segment.from}>
                        <TooltipTrigger asChild>
                            <span
                                className={cn(
                                    'absolute inset-y-0',
                                    segment.asleep
                                        ? 'bg-hatched'
                                        : 'bg-foreground/55',
                                )}
                                style={{
                                    left: `${segment.left}%`,
                                    width: `${segment.width}%`,
                                }}
                            />
                        </TooltipTrigger>
                        <TooltipContent>
                            {segment.asleep ? 'Hibernating' : 'Awake'}{' '}
                            {clockTime(segment.from)} to {clockTime(segment.to)}
                        </TooltipContent>
                    </Tooltip>
                ))}
            </div>
            <div className="flex items-center justify-between type-small text-faint">
                <span>24 h ago</span>
                <span className="flex items-center gap-3">
                    <span className="flex items-center gap-1.5">
                        <span
                            aria-hidden="true"
                            className="h-2 w-3 rounded-[2px] bg-foreground/55"
                        />
                        Awake
                    </span>
                    <span className="flex items-center gap-1.5">
                        <span
                            aria-hidden="true"
                            className="h-2 w-3 rounded-[2px] bg-hatched ring-1 ring-border ring-inset"
                        />
                        <Moon aria-hidden="true" className="size-3" />
                        Hibernating
                    </span>
                </span>
                <span>Now</span>
            </div>
        </div>
    );
}
