import { cn } from '@/lib/utils';
import { SPEED } from './format';

/**
 * A storage's speed as three bars and a word (D170). The word carries it;
 * the bars only make two storages comparable at a glance.
 */
export function SpeedMark({
    rating,
    untested = 'Not tested',
    className,
}: {
    rating: App.Enums.Storage.StorageSpeedRating | null | undefined;
    untested?: string;
    className?: string;
}) {
    const step = rating ? SPEED[rating].step : 0;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-2 type-small',
                className,
            )}
        >
            <span aria-hidden="true" className="flex items-end gap-0.5">
                {[1, 2, 3].map((bar) => (
                    <span
                        key={bar}
                        style={{ height: 4 + bar * 3 }}
                        className={cn(
                            'w-[3px] rounded-full',
                            bar <= step ? 'bg-foreground' : 'bg-border-strong',
                        )}
                    />
                ))}
            </span>
            <span className={cn(!rating && 'text-muted-foreground')}>
                {rating ? SPEED[rating].label : untested}
            </span>
        </span>
    );
}
