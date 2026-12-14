import { Check } from 'lucide-react';
import { Logo } from '@/components/logo';
import { cn } from '@/lib/utils';

/**
 * Outside services an app's `.env.example` names (D162): Stripe for
 * STRIPE_SECRET_KEY. Each one kept becomes an external service node the
 * app connects to; values filled in above go into it, and the app reads
 * them under the same names.
 */
export function OutsideServices({
    found,
    kept,
    onChange,
}: {
    found: App.Data.Projects.InspectedExternalData[];
    kept: string[];
    onChange: (kept: string[]) => void;
}) {
    return (
        <div className="flex flex-col gap-2 border-t pt-4">
            <span className="flex flex-col gap-0.5">
                <span className="type-label text-muted-foreground">
                    Outside services
                </span>
                <span className="type-small text-muted-foreground">
                    Each becomes a node on the canvas that holds its values. The
                    app reads them under the same names.
                </span>
            </span>
            <div className="flex flex-wrap gap-2">
                {found.map((external) => {
                    const checked = kept.includes(external.preset);

                    return (
                        <button
                            key={external.preset}
                            type="button"
                            role="checkbox"
                            aria-checked={checked}
                            title={external.keys.join(', ')}
                            onClick={() =>
                                onChange(
                                    checked
                                        ? kept.filter(
                                              (id) => id !== external.preset,
                                          )
                                        : [...kept, external.preset],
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
                                kind={external.logo}
                                name={external.label}
                                size={20}
                                decorative
                            />
                            {external.label}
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
        </div>
    );
}
