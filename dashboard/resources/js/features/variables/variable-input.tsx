import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * A variable that isn't saved yet, as a row: its key, then a field or the
 * words that say where the value comes from. New project's variables and
 * "Add common settings" use it.
 */
export function VariableLine({
    name,
    htmlFor,
    media,
    tag,
    children,
    note,
    actions,
    className,
}: {
    name: string;
    /** The field the key labels. */
    htmlFor?: string;
    /** 20 px mark of the service the key belongs to. */
    media?: ReactNode;
    /** Beside the key. */
    tag?: ReactNode;
    children: ReactNode;
    note?: ReactNode;
    actions?: ReactNode;
    className?: string;
}) {
    const Key = htmlFor ? 'label' : 'span';

    return (
        <div
            className={cn(
                'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 @lg:grid-cols-[minmax(0,13rem)_minmax(0,1fr)_auto]',
                className,
            )}
        >
            <span className="flex min-w-0 items-center gap-2">
                {media}
                <Key
                    htmlFor={htmlFor}
                    title={name}
                    className="truncate type-mono text-foreground"
                >
                    {name}
                </Key>
                {tag}
            </span>
            <div className="order-last col-span-2 flex min-w-0 flex-col gap-1 @lg:order-none @lg:col-span-1">
                {children}
                {note && (
                    <div className="type-small text-muted-foreground">
                        {note}
                    </div>
                )}
            </div>
            <span className="flex min-h-8 items-center justify-end gap-1">
                {actions}
            </span>
        </div>
    );
}

/** A variable's value; a secret is masked and can be shown while typing. */
export function VariableInput({
    id,
    value,
    onChange,
    secret,
    name,
    placeholder = 'Not set',
    invalid,
    describedBy,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    secret: boolean;
    name: string;
    placeholder?: string;
    invalid?: boolean;
    describedBy?: string;
}) {
    const [shown, setShown] = useState(false);
    // A multiline value would lose its line breaks in a one-line field.
    const multiline = value.includes('\n');
    const hidden = secret && !shown;
    const Icon = hidden ? Eye : EyeOff;

    return (
        <span className="relative flex min-w-0">
            {multiline && !hidden ? (
                <textarea
                    id={id}
                    value={value}
                    rows={Math.min(8, value.split('\n').length)}
                    autoComplete="off"
                    spellCheck={false}
                    aria-invalid={invalid || undefined}
                    aria-describedby={describedBy}
                    onChange={(event) => onChange(event.target.value)}
                    className={cn(
                        'w-full resize-y rounded-md border border-input bg-card px-3 py-2 type-mono shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50',
                        secret && 'pr-10',
                    )}
                />
            ) : (
                <Input
                    id={id}
                    type={hidden ? 'password' : 'text'}
                    value={value}
                    readOnly={multiline}
                    autoComplete="off"
                    spellCheck={false}
                    placeholder={placeholder}
                    aria-invalid={invalid || undefined}
                    aria-describedby={describedBy}
                    onChange={(event) => onChange(event.target.value)}
                    className={cn('bg-card type-mono', secret && 'pr-10')}
                />
            )}
            {secret && (
                <button
                    type="button"
                    aria-label={hidden ? `Show ${name}` : `Hide ${name}`}
                    onClick={() => setShown(hidden)}
                    className="absolute top-0.5 right-0.5 flex size-8 items-center justify-center rounded-md text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <Icon aria-hidden="true" className="size-4" />
                </button>
            )}
        </span>
    );
}
