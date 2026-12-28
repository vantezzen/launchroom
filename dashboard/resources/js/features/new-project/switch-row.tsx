import { useId } from 'react';
import type { ReactNode } from 'react';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { ROW } from './check-layout';

/** Icon tile of a row without a mark of its own. */
export function RowIcon({ children }: { children: ReactNode }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-8 shrink-0 items-center justify-center rounded-[9px] border bg-card text-muted-foreground [&_svg]:size-4"
        >
            {children}
        </span>
    );
}

/** One thing that is created or not: a database, a worker, deploys on push. */
export function SwitchRow({
    media,
    title,
    line,
    checked,
    onChange,
    disabled = false,
    action,
}: {
    media: ReactNode;
    title: ReactNode;
    line?: ReactNode;
    checked: boolean;
    onChange: (checked: boolean) => void;
    disabled?: boolean;
    /** Instead of the switch: what makes it available. */
    action?: ReactNode;
}) {
    const id = useId();

    return (
        <div className={cn(ROW, disabled && 'flex-wrap')}>
            <span className={cn('contents', disabled && '[&>*]:opacity-55')}>
                {media}
            </span>
            <span className="flex min-w-0 flex-1 basis-40 flex-col gap-0.5">
                <span
                    id={`${id}-title`}
                    className={cn(
                        'type-label',
                        disabled && 'text-muted-foreground',
                    )}
                >
                    {title}
                </span>
                {line && (
                    <span
                        id={`${id}-line`}
                        className="min-w-0 type-small [overflow-wrap:anywhere] text-muted-foreground"
                    >
                        {line}
                    </span>
                )}
            </span>
            {action ?? (
                <Switch
                    checked={checked}
                    disabled={disabled}
                    aria-labelledby={`${id}-title`}
                    aria-describedby={line ? `${id}-line` : undefined}
                    onCheckedChange={onChange}
                />
            )}
        </div>
    );
}
