import { Check } from 'lucide-react';
import { useId } from 'react';
import type { CSSProperties } from 'react';
import { Logo } from '@/components/logo';
import { listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { labelOf, vocabulary } from '@/lib/vocabulary';
import { sourceLabel } from './sources';
import type { SourceKind, SourceOption } from './sources';

type Group = App.Enums.Imports.ImportSourceGroup;

/** Tile groups in order; a Docker host only joins once it has a reader. */
const GROUPS: Group[] = ['panel', 'hosted', 'docker'];

/** The logo tile of a source (Dokploy has no mark: its monogram). */
export function SourceLogo({
    kind,
    size = 32,
    className,
}: {
    kind: SourceKind;
    size?: 20 | 32 | 44;
    className?: string;
}) {
    return (
        <Logo
            kind={kind}
            name={sourceLabel(kind)}
            size={size}
            decorative
            className={className}
        />
    );
}

/**
 * Step 1, Source (docs/notes 04 §1): the platforms as logo tiles in their
 * groups (self-hosted panels, hosted platforms), one line each of what
 * comes across. A radio group: arrow keys move inside it. Platforms
 * without a reader yet are one quiet line, not a wall of greyed tiles.
 */
export function SourcePicker({
    options,
    value,
    onChange,
}: {
    options: SourceOption[];
    value: SourceKind | null;
    onChange: (kind: SourceKind) => void;
}) {
    const name = useId();
    const available = options.filter((option) => option.available);
    const groups = GROUPS.map((group) => ({
        group,
        options: available.filter((option) => option.group === group),
    })).filter((entry) => entry.options.length > 0);
    const later = options.filter(
        (option) => !option.available && option.group !== 'docker',
    );

    return (
        <div className="flex flex-col gap-5">
            <div
                role="radiogroup"
                aria-label="Platform to import from"
                className="grid gap-5 sm:grid-flow-col sm:[grid-template-columns:var(--cols)]"
                style={
                    {
                        '--cols': groups
                            .map((entry) => `${entry.options.length}fr`)
                            .join(' '),
                    } as CSSProperties
                }
            >
                {groups.map((entry) => (
                    <div
                        key={entry.group}
                        className="flex min-w-0 flex-col gap-2.5"
                    >
                        <span className="type-small text-muted-foreground">
                            {labelOf(
                                vocabulary.Imports.ImportSourceGroup,
                                entry.group,
                            )}
                        </span>
                        <div
                            className="grid gap-3 sm:[grid-template-columns:repeat(var(--n),minmax(0,1fr))]"
                            style={
                                {
                                    '--n': entry.options.length,
                                } as CSSProperties
                            }
                        >
                            {entry.options.map((option) => (
                                <SourceTile
                                    key={option.kind}
                                    name={name}
                                    option={option}
                                    selected={value === option.kind}
                                    onSelect={() => onChange(option.kind)}
                                />
                            ))}
                        </div>
                    </div>
                ))}
            </div>
            {later.length > 0 && (
                <p className="type-small text-muted-foreground">
                    Coming later:{' '}
                    {listNames(later.map((option) => option.label))}.
                </p>
            )}
        </div>
    );
}

function SourceTile({
    name,
    option,
    selected,
    onSelect,
}: {
    name: string;
    option: SourceOption;
    selected: boolean;
    onSelect: () => void;
}) {
    return (
        <label
            className={cn(
                'relative flex min-w-0 cursor-pointer items-center gap-3.5 rounded-xl border bg-card p-4 text-left shadow-card transition-[border-color,box-shadow] duration-fast sm:min-h-36 sm:flex-col sm:items-start sm:justify-between sm:gap-4',
                'has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-offset-2 has-[:focus-visible]:ring-offset-background',
                selected
                    ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                    : 'hover:border-border-strong',
            )}
        >
            <input
                type="radio"
                name={name}
                value={option.kind}
                checked={selected}
                onChange={onSelect}
                className="sr-only"
            />
            <SourceLogo kind={option.kind} size={44} />
            <span className="flex min-w-0 flex-col gap-0.5 pr-5 sm:pr-0">
                <span className="type-label text-[14px]">{option.label}</span>
                <span className="type-small text-muted-foreground">
                    {option.summary}
                </span>
            </span>
            <span
                aria-hidden="true"
                className={cn(
                    'absolute top-1/2 right-4 flex size-5 -translate-y-1/2 items-center justify-center rounded-full border transition-colors duration-fast sm:top-3 sm:right-3 sm:translate-y-0',
                    selected
                        ? 'border-foreground bg-foreground text-background'
                        : 'border-border-strong',
                )}
            >
                {selected && <Check className="size-3" strokeWidth={3} />}
            </span>
        </label>
    );
}
