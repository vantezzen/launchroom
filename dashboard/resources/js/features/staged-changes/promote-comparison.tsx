import { RolledBackNote } from '@/features/deployments/rolled-back-note';
import { Link, router } from '@inertiajs/react';
import { ArrowUpRight, TriangleAlert } from 'lucide-react';
import { useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { shortSha } from '@/lib/format';
import { cn } from '@/lib/utils';
import { canvas } from '@/routes/projects';
import { store } from '@/routes/promotions';
import { displayValue, EffectBadge } from './effect-badge';
import {
    heldBackSentence,
    KIND_WORDS,
    kindCounts,
    promoteBlockedReason,
    selectionSummary,
} from './promote-words';
import { diffColumns, diffValues } from './value-diff';

/*
 * Compare & promote's comparison (flows §12, direction §9.10, U34): the
 * differences per service with + / ~ / − gutters and their words, object
 * values field by field, secrets inline, and the summary card whose
 * disabled actions say why beside them.
 */

type Comparison = App.Data.Promotions.PromotionComparisonData;
type Item = App.Data.Promotions.PromotionItem;
type SecretInput = { value: string; copy: boolean };

/**
 * The row's text: what happens in the target, in app vocabulary.
 */
function itemLabel(item: Item, to: string): string {
    if (item.type === 'service') {
        return item.kind === 'removed'
            ? `Remove from ${to}`
            : `New ${item.label} in ${to}`;
    }

    if (item.type === 'triggers') {
        return 'Deploy triggers';
    }

    const verb =
        item.kind === 'added'
            ? 'added'
            : item.kind === 'removed'
              ? 'removed'
              : 'changed';

    return `${item.label.charAt(0).toUpperCase()}${item.label.slice(1)} ${verb}`;
}

/** Field rows of an object value: label left, value right. */
function FieldGrid({
    rows,
}: {
    rows: { key: string; label: string; value: ReactNode }[];
}) {
    return (
        <dl className="grid grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-3 gap-y-0.5">
            {rows.map((row) => (
                <div key={row.key} className="contents">
                    <dt className="type-small text-muted-foreground">
                        {row.label}
                    </dt>
                    <dd className="min-w-0">{row.value}</dd>
                </div>
            ))}
        </dl>
    );
}

/** `old → new` in mono, the old value struck through. */
function BeforeAfter({ before, after }: { before: string; after: string }) {
    return (
        <span className="flex flex-wrap items-baseline gap-x-1.5 type-mono-small text-muted-foreground">
            <span className="break-all line-through decoration-muted-foreground/60">
                {before}
            </span>
            <span aria-hidden="true">→</span>
            <span className="sr-only">changes to</span>
            <span className="break-all text-foreground">{after}</span>
        </span>
    );
}

/**
 * What changes, field by field for object values (a health check, deploy
 * triggers), never as raw JSON (U34). A conflict shows each environment's
 * value and what both started from.
 */
export function ValueChange({
    item,
    from,
    to,
}: {
    item: Item;
    from: string;
    to: string;
}) {
    if (item.conflict) {
        const names = [from, to, ...(item.base !== null ? ['Before'] : [])];
        const columns = diffColumns([
            item.after,
            item.before,
            ...(item.base !== null ? [item.base] : []),
        ]);
        const plain = [
            item.after === null && item.kind === 'removed'
                ? 'removed'
                : displayValue(item.after) || 'set',
            displayValue(item.before) || 'set',
            ...(item.base !== null ? [displayValue(item.base)] : []),
        ];

        return (
            <div className="max-w-full min-w-0 overflow-x-auto">
                <table className="type-small">
                    <thead>
                        <tr className="text-left text-muted-foreground">
                            {columns && (
                                <th className="pr-4 font-normal">
                                    <span className="sr-only">Field</span>
                                </th>
                            )}
                            {names.map((name) => (
                                <th key={name} className="pr-4 font-medium">
                                    {name}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="type-mono-small">
                        {columns ? (
                            columns.map((column) => (
                                <tr key={column.key}>
                                    <th
                                        scope="row"
                                        className="pr-4 text-left font-sans font-normal text-muted-foreground"
                                    >
                                        {column.label}
                                    </th>
                                    {column.values.map((value, index) => (
                                        <td
                                            key={names[index]}
                                            className="pr-4 whitespace-nowrap"
                                        >
                                            {value}
                                        </td>
                                    ))}
                                </tr>
                            ))
                        ) : (
                            <tr>
                                {plain.map((value, index) => (
                                    <td
                                        key={names[index]}
                                        className="pr-4 whitespace-nowrap"
                                    >
                                        {value}
                                    </td>
                                ))}
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
        );
    }

    if (item.kind === 'added') {
        if (item.after === null) {
            return null;
        }

        const fields = diffValues('{}', item.after);

        return fields ? (
            <FieldGrid
                rows={fields.map((field) => ({
                    key: field.key,
                    label: field.label,
                    value: (
                        <span className="type-mono-small break-all text-muted-foreground">
                            {field.after}
                        </span>
                    ),
                }))}
            />
        ) : (
            <span className="type-mono-small break-all text-muted-foreground">
                {displayValue(item.after)}
            </span>
        );
    }

    if (
        item.kind !== 'changed' ||
        (item.before === null && item.after === null)
    ) {
        return null;
    }

    const fields = diffValues(item.before, item.after);

    return fields ? (
        <FieldGrid
            rows={fields.map((field) => ({
                key: field.key,
                label: field.label,
                value: (
                    <BeforeAfter before={field.before} after={field.after} />
                ),
            }))}
        />
    ) : (
        <BeforeAfter
            before={displayValue(item.before)}
            after={displayValue(item.after)}
        />
    );
}

function ItemRow({
    item,
    checked,
    disabled,
    secret,
    from,
    to,
    onToggle,
    onSecret,
}: {
    item: Item;
    checked: boolean;
    disabled: boolean;
    secret: SecretInput;
    from: string;
    to: string;
    onToggle: (checked: boolean) => void;
    onSecret: (input: SecretInput) => void;
}) {
    const id = `item-${item.path}`;
    const sign = KIND_WORDS[item.kind];

    return (
        <li className="flex items-start gap-3 py-3 pr-4">
            <span
                aria-hidden="true"
                className={cn(
                    'flex w-7 shrink-0 justify-center self-stretch border-l-2 pt-0.5 type-mono',
                    item.kind === 'added' && 'border-status-ok text-status-ok',
                    item.kind === 'changed' && 'border-signal text-signal',
                    item.kind === 'removed' &&
                        'border-status-error text-status-error',
                )}
            >
                {sign.sign}
            </span>
            <Checkbox
                id={id}
                className="mt-0.5"
                checked={checked}
                disabled={disabled || !item.selectable}
                onCheckedChange={(next) => onToggle(next === true)}
            />
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <Label
                    htmlFor={id}
                    className="flex flex-wrap items-center gap-2 type-body font-normal"
                >
                    <span className="sr-only">{sign.word}:</span>
                    <span>{itemLabel(item, to)}</span>
                    {item.secret && (
                        <Badge variant="outline" className="font-normal">
                            Secret
                        </Badge>
                    )}
                    {item.conflict && (
                        <Badge
                            variant="outline"
                            className="gap-1 font-normal text-status-progress"
                        >
                            <TriangleAlert aria-hidden="true" />
                            Conflict
                        </Badge>
                    )}
                    <span className="sm:hidden">
                        <EffectBadge effect={item.effect} />
                    </span>
                    {item.promotion === 'environment_specific' && (
                        <span className="type-small text-muted-foreground">
                            Environment-specific
                        </span>
                    )}
                </Label>
                <ValueChange item={item} from={from} to={to} />
                {item.conflict && (
                    <span className="type-small text-muted-foreground">
                        Changed in both. Check it to take {from}’s value, or
                        leave it unchecked to keep {to}’s.
                    </span>
                )}
                {item.warning && (
                    <span className="flex items-center gap-1.5 type-small text-status-error">
                        <TriangleAlert
                            aria-hidden="true"
                            className="size-3.5"
                        />
                        {item.warning}
                    </span>
                )}
                {item.note && (
                    <span className="type-small text-muted-foreground">
                        {item.note}
                    </span>
                )}
                {item.acceptsValue && checked && (
                    <div className="flex flex-col gap-2 pt-1 sm:flex-row sm:items-center">
                        <Input
                            type="password"
                            autoComplete="new-password"
                            aria-label={`Value of ${item.key ?? ''} in ${to}`}
                            placeholder={
                                item.needsValue
                                    ? `Value for ${to}`
                                    : `New value for ${to} (optional)`
                            }
                            className="h-8 type-mono-small sm:max-w-72"
                            value={secret.value}
                            disabled={secret.copy || disabled}
                            onChange={(event) =>
                                onSecret({
                                    value: event.target.value,
                                    copy: false,
                                })
                            }
                        />
                        <label
                            className={cn(
                                'flex items-center gap-2 type-small',
                                !item.canCopyValue && 'text-muted-foreground',
                            )}
                        >
                            <Checkbox
                                checked={secret.copy}
                                disabled={!item.canCopyValue || disabled}
                                onCheckedChange={(next) =>
                                    onSecret({ value: '', copy: next === true })
                                }
                            />
                            Copy the value from {from}
                        </label>
                        {item.copyBlockedReason && (
                            <span className="type-small text-muted-foreground">
                                {item.copyBlockedReason}
                            </span>
                        )}
                    </div>
                )}
            </div>
            <span className="max-sm:hidden">
                <EffectBadge effect={item.effect} />
            </span>
        </li>
    );
}

/**
 * The selected changes as counts (DPL-7): the same signs as the rows, the
 * number and its word ("2 added"), so no glyph stands alone (U34).
 */
function KindTiles({ items }: { items: Item[] }) {
    return (
        <ul className="grid grid-cols-3 gap-2" aria-label="Selected changes">
            {kindCounts(items).map(({ kind, total, text }) => (
                <li
                    key={kind}
                    className="flex flex-col gap-0.5 rounded-lg border bg-recessed px-2.5 py-2"
                >
                    <span className="flex items-baseline gap-1.5">
                        <span
                            aria-hidden="true"
                            className={cn(
                                'type-mono',
                                total === 0
                                    ? 'text-muted-foreground'
                                    : kind === 'added'
                                      ? 'text-status-ok'
                                      : kind === 'changed'
                                        ? 'text-signal'
                                        : 'text-status-error',
                            )}
                        >
                            {KIND_WORDS[kind].sign}
                        </span>
                        <span
                            aria-hidden="true"
                            className="type-heading tabular-nums"
                        >
                            {total}
                        </span>
                    </span>
                    <span
                        aria-hidden="true"
                        className="type-small text-muted-foreground"
                    >
                        {KIND_WORDS[kind].word}
                    </span>
                    <span className="sr-only">{text}</span>
                </li>
            ))}
        </ul>
    );
}

/**
 * Which code moves (DPL-7): what the target runs now, then what it gets,
 * with the provider's compare view when there is one.
 */
function CommitRange({
    image,
    from,
    to,
}: {
    image: App.Data.Promotions.PromotionImageData;
    from: string;
    to: string;
}) {
    return (
        <span className="flex min-w-0 flex-col gap-0.5 type-small text-muted-foreground">
            {image.targetCommitSha && (
                <span className="flex min-w-0 items-baseline gap-1.5">
                    <span className="shrink-0">{to}</span>
                    <span className="shrink-0 type-mono-small text-foreground">
                        {shortSha(image.targetCommitSha)}
                    </span>
                    <span className="truncate">
                        {image.targetCommitMessage}
                    </span>
                </span>
            )}
            <span className="flex min-w-0 items-baseline gap-1.5">
                <span className="shrink-0">
                    {image.targetCommitSha ? (
                        <>
                            <span aria-hidden="true">→ </span>
                            <span className="sr-only">becomes </span>
                        </>
                    ) : null}
                    {from}
                </span>
                <span className="shrink-0 type-mono-small text-foreground">
                    {shortSha(image.commitSha ?? null)}
                </span>
                <span className="truncate">{image.commitMessage}</span>
            </span>
            {image.compareUrl && (
                <a
                    href={image.compareUrl}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-0.5 self-start text-foreground underline-offset-4 hover:underline"
                >
                    Compare commits
                    <ArrowUpRight aria-hidden="true" className="size-3" />
                </a>
            )}
        </span>
    );
}

export function Comparison({
    project,
    comparison,
    canDeploy,
}: {
    project: Pick<App.Data.Canvas.ProjectData, 'id'>;
    comparison: Comparison;
    canDeploy: boolean;
}) {
    const from = comparison.from.name;
    const to = comparison.to.name;
    const byPath = useMemo(
        () => new Map(comparison.items.map((item) => [item.path, item])),
        [comparison.items],
    );
    const [selected, setSelected] = useState<Set<string>>(
        () =>
            new Set(
                comparison.items
                    .filter((item) => item.selected)
                    .map((item) => item.path),
            ),
    );
    const [secrets, setSecrets] = useState<Record<string, SecretInput>>({});
    const [images, setImages] = useState<Set<string>>(
        () =>
            new Set(
                comparison.images
                    .filter((image) => image.sameInputs)
                    .map((image) => image.serviceId),
            ),
    );
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const disabled = !comparison.canPromote;

    const toggle = (item: Item, checked: boolean) =>
        setSelected((current) => {
            const next = new Set(current);

            if (checked) {
                next.add(item.path);
                // Dependencies come along (a variable needs its service).
                item.dependsOn.forEach((path) => {
                    if (byPath.get(path)?.selectable) {
                        next.add(path);
                    }
                });
            } else {
                next.delete(item.path);
                // Dependents go too.
                comparison.items.forEach((other) => {
                    if (other.dependsOn.includes(item.path)) {
                        next.delete(other.path);
                    }
                });
            }

            return next;
        });

    const groups = useMemo(() => {
        const services = new Map(
            comparison.services.map((service) => [service.id, service]),
        );
        const result: {
            key: string;
            title: string;
            subtitle: string | null;
            items: Item[];
        }[] = [];

        comparison.services.forEach((service) => {
            const items = comparison.items.filter(
                (item) =>
                    item.serviceId === service.id &&
                    !item.path.startsWith('connections.'),
            );
            const connections = comparison.items.filter(
                (item) =>
                    item.path.startsWith('connections.') &&
                    item.serviceId === service.id,
            );

            if (items.length + connections.length > 0) {
                result.push({
                    key: service.id,
                    title: service.name,
                    subtitle: service.kind,
                    items: [...items, ...connections],
                });
            }
        });

        const project = comparison.items.filter(
            (item) => item.serviceId === null || !services.has(item.serviceId),
        );

        if (project.length > 0) {
            result.push({
                key: 'project',
                title: 'Shared variables and environment',
                subtitle: null,
                items: project,
            });
        }

        return result;
    }, [comparison]);

    const count = [...selected].filter((path) => byPath.has(path)).length;
    const restarts = [
        ...new Set(
            comparison.items
                .filter(
                    (item) =>
                        selected.has(item.path) &&
                        item.effect !== 'none' &&
                        item.serviceId,
                )
                .map(
                    (item) =>
                        comparison.services.find(
                            (service) => service.id === item.serviceId,
                        )?.name,
                )
                .filter((name): name is string => Boolean(name)),
        ),
    ];
    const missingValues = comparison.items.filter((item) => {
        const input = secrets[item.path];

        return (
            selected.has(item.path) &&
            item.needsValue &&
            !(input?.copy || (input?.value ?? '') !== '')
        );
    });

    const reason = comparison.canPromote
        ? promoteBlockedReason({
              changes: count,
              images: images.size,
              missing: missingValues.map((item) => item.key ?? item.label),
              from,
          })
        : `Promoting into ${to} needs the developer role or higher.`;
    const blocked = processing || reason !== null;
    const both = canDeploy && comparison.canPromote;
    const held = heldBackSentence(comparison.items, to);

    const submit = (deploy: boolean) => {
        setProcessing(true);
        setError(null);

        router.post(
            store(project.id).url,
            {
                from: comparison.from.id,
                to: comparison.to.id,
                deploy,
                items: [...selected]
                    .filter((path) => byPath.has(path))
                    .map((path) => ({
                        path,
                        value:
                            secrets[path]?.value === ''
                                ? null
                                : (secrets[path]?.value ?? null),
                        copyValue: secrets[path]?.copy ?? false,
                    })),
                images: [...images],
            },
            {
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            'The changes could not be staged.',
                    ),
                onFinish: () => setProcessing(false),
            },
        );
    };

    if (comparison.items.length === 0 && comparison.images.length === 0) {
        return (
            <section className="flex flex-col items-start gap-3">
                <p className="max-w-[65ch] type-body text-muted-foreground">
                    Nothing to promote: {to} already matches {from}.{' '}
                    {comparison.baseDescription}
                </p>
                <Button variant="outline" size="sm" asChild>
                    <Link href={canvas([project.id, comparison.from.id]).url}>
                        Open {from}
                    </Link>
                </Button>
            </section>
        );
    }

    return (
        <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_300px]">
            <div className="flex min-w-0 flex-col gap-4">
                <RolledBackNote services={comparison.rolledBack} />
                {held && (
                    <p className="max-w-[65ch] type-small text-muted-foreground">
                        {held}
                    </p>
                )}
                {groups.map((group) => (
                    <section
                        key={group.key}
                        aria-labelledby={`group-${group.key}`}
                        className="overflow-hidden rounded-[14px] border bg-card shadow-card"
                    >
                        <div className="flex items-baseline gap-2 border-b px-4 py-3">
                            <h2
                                id={`group-${group.key}`}
                                className="type-heading"
                            >
                                {group.title}
                            </h2>
                            {group.subtitle && (
                                <span className="type-small text-muted-foreground">
                                    {group.subtitle}
                                </span>
                            )}
                        </div>
                        <ul className="flex flex-col divide-y">
                            {group.items.map((item) => (
                                <ItemRow
                                    key={item.path}
                                    item={item}
                                    checked={selected.has(item.path)}
                                    disabled={disabled}
                                    secret={
                                        secrets[item.path] ?? {
                                            value: '',
                                            copy: false,
                                        }
                                    }
                                    from={from}
                                    to={to}
                                    onToggle={(checked) =>
                                        toggle(item, checked)
                                    }
                                    onSecret={(input) =>
                                        setSecrets((current) => ({
                                            ...current,
                                            [item.path]: input,
                                        }))
                                    }
                                />
                            ))}
                        </ul>
                    </section>
                ))}
            </div>

            <aside className="flex flex-col gap-6 self-start lg:sticky lg:top-0">
                {comparison.images.length > 0 && (
                    <section
                        aria-labelledby="images-title"
                        className="flex flex-col gap-3 rounded-[14px] border bg-card p-4 shadow-card"
                    >
                        <div className="flex flex-col gap-1">
                            <h2 id="images-title" className="type-label">
                                Also promote images
                            </h2>
                            <p className="type-small text-muted-foreground">
                                {to} deploys the commit that runs in {from}. If
                                the build inputs match, the image is reused.
                                Otherwise it’s rebuilt with {to}’s values.
                            </p>
                        </div>
                        <ul className="flex flex-col gap-3">
                            {comparison.images.map((image) => (
                                <li
                                    key={image.serviceId}
                                    className="flex items-start gap-3"
                                >
                                    <Checkbox
                                        id={`image-${image.serviceId}`}
                                        className="mt-0.5"
                                        checked={images.has(image.serviceId)}
                                        disabled={disabled}
                                        onCheckedChange={(next) =>
                                            setImages((current) => {
                                                const copy = new Set(current);

                                                if (next === true) {
                                                    copy.add(image.serviceId);
                                                } else {
                                                    copy.delete(
                                                        image.serviceId,
                                                    );
                                                }

                                                return copy;
                                            })
                                        }
                                    />
                                    <Label
                                        htmlFor={`image-${image.serviceId}`}
                                        className="flex flex-col items-start gap-0.5 type-body font-normal"
                                    >
                                        <span>{image.name}</span>
                                        <CommitRange
                                            image={image}
                                            from={from}
                                            to={to}
                                        />
                                        <span className="type-small text-muted-foreground">
                                            {image.sameInputs
                                                ? 'Build inputs match, so the image is reused.'
                                                : `Rebuilt in ${to}: ${image.differences.join(', ')} differ.`}
                                        </span>
                                    </Label>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="flex flex-col gap-3 rounded-[14px] border bg-card p-4 shadow-card">
                    <p className="type-body font-medium tabular-nums">
                        {selectionSummary(count, images.size, to)}
                    </p>
                    {count > 0 && (
                        <KindTiles
                            items={comparison.items.filter((item) =>
                                selected.has(item.path),
                            )}
                        />
                    )}
                    {restarts.length > 0 && (
                        <p className="type-small text-muted-foreground">
                            Restarts{' '}
                            {restarts.length > 1
                                ? `${restarts.slice(0, -1).join(', ')} and ${restarts.at(-1)}`
                                : restarts[0]}
                            .
                            {comparison.targetHasStagedChanges &&
                                ` ${to}’s staged changes deploy with it.`}
                        </p>
                    )}
                    {error && (
                        <p
                            role="alert"
                            className="type-small text-status-error"
                        >
                            {error}
                        </p>
                    )}
                    <div className="flex flex-col gap-2">
                        <ReasonHint
                            reason={reason}
                            className="[&>span]:w-full [&>span>button]:w-full"
                        >
                            {both ? (
                                <Button
                                    onClick={() => submit(true)}
                                    disabled={blocked}
                                >
                                    Promote and deploy
                                </Button>
                            ) : (
                                <Button
                                    onClick={() => submit(false)}
                                    disabled={blocked}
                                >
                                    Stage only
                                </Button>
                            )}
                        </ReasonHint>
                        {both && (
                            <Button
                                variant="outline"
                                onClick={() => submit(false)}
                                disabled={blocked}
                            >
                                Stage only
                            </Button>
                        )}
                        {reason === null && (
                            <p className="type-small text-muted-foreground">
                                {canDeploy
                                    ? `Stage only adds them to ${to}’s staged changes for review.`
                                    : `They’re added to ${to}’s staged changes for someone who can deploy.`}
                            </p>
                        )}
                    </div>
                </section>
            </aside>
        </div>
    );
}
