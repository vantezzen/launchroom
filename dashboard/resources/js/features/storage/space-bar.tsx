import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import { usedPercent } from './format';

/**
 * How full a storage is and by whom: services, old copies, everything else
 * on the disk, and the free rest as the empty track. Monochrome, because
 * the shares have an order and no meaning of their own; amber and red only
 * when it runs full.
 */
export function SpaceBar({
    total,
    free,
    services,
    copies,
    legend = false,
    plain = false,
    className,
}: {
    total: number | null;
    free: number | null;
    services: number;
    copies: number;
    legend?: boolean;
    /** Only how full it is, not by whom. */
    plain?: boolean;
    className?: string;
}) {
    const percent = usedPercent(total, free);

    if (total === null || free === null || percent === null) {
        return (
            <div
                className={cn('h-2 rounded-full bg-border', className)}
                aria-hidden="true"
            />
        );
    }

    const used = total - free;
    const ours = plain ? used : Math.min(used, services);
    const old = Math.min(used - ours, copies);
    const other = used - ours - old;
    const tone =
        percent >= 90
            ? 'bg-status-error'
            : percent >= 80
              ? 'bg-status-progress'
              : 'bg-foreground';
    const parts = [
        { key: 'services', label: 'Services', bytes: ours, className: tone },
        {
            key: 'copies',
            label: 'Old copies',
            bytes: old,
            className:
                'bg-[repeating-linear-gradient(135deg,var(--muted-foreground)_0_2px,transparent_2px_4px)]',
        },
        {
            key: 'other',
            label: 'Other files',
            bytes: other,
            className: 'bg-border-strong',
        },
    ].filter((part) => part.bytes > 0);

    return (
        <div className={cn('flex flex-col gap-2.5', className)}>
            <div
                role="meter"
                aria-label="Space used"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(percent)}
                className="flex h-2 gap-0.5 overflow-hidden rounded-full bg-border"
            >
                {parts.map((part) => (
                    <span
                        key={part.key}
                        className={cn('h-full', part.className)}
                        style={{
                            width: `${(part.bytes * 100) / total}%`,
                            minWidth: 3,
                        }}
                    />
                ))}
            </div>
            {legend && (
                <ul className="flex flex-wrap gap-x-5 gap-y-1 type-small text-muted-foreground">
                    {parts.map((part) => (
                        <li
                            key={part.key}
                            className="inline-flex items-center gap-1.5"
                        >
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'size-2 rounded-[2px]',
                                    part.className,
                                )}
                            />
                            <span className="text-foreground">
                                {part.label}
                            </span>
                            <span className="tabular-nums">
                                {formatBytes(part.bytes)}
                            </span>
                        </li>
                    ))}
                    <li className="inline-flex items-center gap-1.5">
                        <span
                            aria-hidden="true"
                            className="size-2 rounded-[2px] bg-border"
                        />
                        <span className="text-foreground">Free</span>
                        <span className="tabular-nums">
                            {formatBytes(free)}
                        </span>
                    </li>
                </ul>
            )}
            {legend && !plain && other > 0 && (
                <p className="type-small text-muted-foreground">
                    Other files include the operating system and files
                    launchroom doesn’t manage.
                </p>
            )}
        </div>
    );
}
