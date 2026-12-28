import { Check } from 'lucide-react';
import { Logo } from '@/components/logo';
import { cn } from '@/lib/utils';

/** A service that can use the new one's connection variables. */
export type Consumer = { id: string; name: string; logo: string };

/** "Connect it to…" in the database, bucket and external service forms. */
export function ConnectTo({
    consumers,
    value,
    onChange,
    helper,
    errors,
}: {
    consumers: Consumer[];
    value: string[];
    onChange: (value: string[]) => void;
    helper?: string;
    errors: Record<string, string>;
}) {
    const error = errors.connectTo ?? errors['connectTo.0'];

    if (consumers.length === 0) {
        return null;
    }

    return (
        <fieldset className="grid gap-2">
            <legend className="mb-1 type-label">Connect it to…</legend>
            {helper && (
                <p className="-mt-1 mb-1 type-small text-muted-foreground">
                    {helper}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                {consumers.map((consumer) => {
                    const checked = value.includes(consumer.id);

                    return (
                        <button
                            key={consumer.id}
                            type="button"
                            role="checkbox"
                            aria-checked={checked}
                            onClick={() =>
                                onChange(
                                    checked
                                        ? value.filter(
                                              (id) => id !== consumer.id,
                                          )
                                        : [...value, consumer.id],
                                )
                            }
                            className={cn(
                                'inline-flex h-9 items-center gap-2 rounded-full border bg-card pr-3 pl-1.5 type-label transition-[border-color,box-shadow] duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                                checked
                                    ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                                    : 'text-muted-foreground hover:border-border-strong',
                            )}
                        >
                            <Logo
                                kind={consumer.logo}
                                name={consumer.name}
                                size={20}
                                decorative
                            />
                            {consumer.name}
                            {checked && (
                                <Check
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            )}
                        </button>
                    );
                })}
            </div>
            {error && <p className="type-small text-status-error">{error}</p>}
        </fieldset>
    );
}
