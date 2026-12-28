import { ServiceGlyph } from '@/components/service-glyph';
import { cn } from '@/lib/utils';

type Engine = App.Data.Canvas.DatabaseEngineOptionData;

/**
 * The choice of a database engine: one tile per engine. The Add sheet on the
 * canvas and New project both use it (docs/08 §13.1).
 */
export function EngineTiles({
    engines,
    value,
    onChange,
    recommended = [],
    label = 'Engine',
    className,
}: {
    engines: Engine[];
    value: App.Enums.DatabaseEngine | null;
    onChange: (engine: Engine) => void;
    /** Engines that fit the detected framework. */
    recommended?: string[];
    label?: string;
    className?: string;
}) {
    const picked = engines.findIndex((engine) => engine.engine === value);

    const move = (from: number, step: number, group: HTMLElement | null) => {
        const next = (from + step + engines.length) % engines.length;

        onChange(engines[next]);
        group
            ?.querySelectorAll<HTMLButtonElement>('[role="radio"]')
            [next]?.focus();
    };

    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={cn('grid grid-cols-2 gap-3 sm:grid-cols-3', className)}
        >
            {engines.map((option, index) => {
                const checked = index === picked;

                return (
                    <button
                        key={option.engine}
                        type="button"
                        role="radio"
                        aria-checked={checked}
                        tabIndex={index === Math.max(picked, 0) ? 0 : -1}
                        onClick={() => onChange(option)}
                        onKeyDown={(event) => {
                            const step = {
                                ArrowRight: 1,
                                ArrowDown: 1,
                                ArrowLeft: -1,
                                ArrowUp: -1,
                            }[event.key];

                            if (step !== undefined) {
                                event.preventDefault();
                                move(
                                    index,
                                    step,
                                    event.currentTarget.parentElement,
                                );
                            }
                        }}
                        className={cn(
                            'flex min-h-24 flex-col items-center justify-center gap-2.5 rounded-xl border bg-card p-4 text-center transition-[border-color,box-shadow] duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                            checked
                                ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                                : 'hover:border-border-strong',
                        )}
                    >
                        <ServiceGlyph logo={option.engine} />
                        <span className="flex flex-col gap-0.5">
                            <span className="type-label">{option.label}</span>
                            {recommended.includes(option.engine) ? (
                                <span className="type-small text-foreground">
                                    Recommended
                                </span>
                            ) : (
                                option.tagline && (
                                    <span className="type-small text-muted-foreground">
                                        {option.tagline}
                                    </span>
                                )
                            )}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}
