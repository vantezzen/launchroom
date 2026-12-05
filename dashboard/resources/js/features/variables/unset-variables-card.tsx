import { Link } from '@inertiajs/react';
import {
    Check,
    ChevronRight,
    KeyRound,
    ListChecks,
    Plus,
    Search,
    TriangleAlert,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { cn } from '@/lib/utils';
import { CommonVariablesDialog } from './common-variables-dialog';
import type { ServiceRoute } from './links';
import { variablesHref } from './links';
import {
    SEARCH_FROM,
    unsetGroups,
    unsetHeadline,
    visibleKeys,
} from './unset-summary';

type Plan = App.Data.Canvas.DetectedPlanData;

/**
 * Build's one summary of the settings the code reads (U20, docs/04 §4):
 * a sentence with the count and what it means, the groups as chips, then
 * Required (secrets the app can't start without, each with Add), Common
 * (with "Add the common ones") and Optional, folded. Replaces one warning
 * per unset variable: most of them have a default in the code.
 */
export function UnsetVariablesCard({
    plan,
    route,
    canUpdate,
}: {
    plan: Plan;
    /** The service; without it (a preview) nothing links. */
    route?: ServiceRoute;
    canUpdate: boolean;
}) {
    const [adding, setAdding] = useState(false);
    const unset = plan.unsetVariables;
    const required = plan.requiredSecrets.filter((secret) =>
        plan.missingSecrets.includes(secret.name),
    );

    if (unset === null || (unset.total === 0 && required.length === 0)) {
        return plan.envReferences.length > 0 && unset !== null ? (
            <p className="flex items-center gap-2 rounded-xl border bg-card px-4 py-3 type-body text-muted-foreground">
                <Check
                    aria-hidden="true"
                    className="size-4 shrink-0 text-status-ok"
                />
                Every setting your code reads is set.
            </p>
        ) : null;
    }

    const headline = unsetHeadline(unset, required.length);
    const groups = unsetGroups(unset, required.length);
    const optional = [...unset.withoutDefault, ...unset.withDefault];
    const links = route !== undefined && canUpdate;

    return (
        <section
            aria-label="Settings your code reads"
            data-setting="unset-variables"
            className="overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="flex flex-col gap-4 p-5">
                <div className="flex items-start gap-3.5">
                    <span
                        aria-hidden="true"
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-lg bg-recessed [&>svg]:size-4',
                            required.length > 0
                                ? 'text-status-progress'
                                : 'text-muted-foreground',
                        )}
                    >
                        {required.length > 0 ? (
                            <TriangleAlert />
                        ) : (
                            <ListChecks />
                        )}
                    </span>
                    <div className="flex min-w-0 flex-col gap-0.5">
                        <h4 className="type-heading">{headline.title}</h4>
                        {headline.detail && (
                            <p className="type-body text-muted-foreground">
                                {headline.detail}
                            </p>
                        )}
                    </div>
                </div>
                <ul
                    className="flex flex-wrap gap-2 sm:pl-[3.125rem]"
                    aria-label="Groups"
                >
                    <GroupChip
                        label="Required"
                        count={groups.required}
                        tone={groups.required > 0 ? 'warning' : 'ok'}
                    />
                    <GroupChip label="Common" count={groups.common} />
                    <GroupChip label="Optional" count={groups.optional} />
                </ul>
            </div>

            {required.length > 0 && (
                <Group
                    title="Required"
                    description="launchroom can’t generate these. A deploy without them stops before the app starts."
                >
                    <ul className="flex flex-col divide-y rounded-lg border">
                        {required.map((secret) => (
                            <li
                                key={secret.name}
                                className="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-3 py-2.5"
                            >
                                <KeyRound
                                    aria-hidden="true"
                                    className="size-3.5 shrink-0 text-status-progress"
                                />
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <code className="truncate type-mono">
                                        {secret.name}
                                    </code>
                                    {secret.reason && (
                                        <span className="type-small text-muted-foreground">
                                            {secret.reason}
                                        </span>
                                    )}
                                </span>
                                {links && (
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={variablesHref(route, {
                                                add: secret.name,
                                                type: 'secret',
                                            })}
                                        >
                                            Add as a secret
                                        </Link>
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </Group>
            )}

            {unset.common.length > 0 && (
                <Group
                    title="Common"
                    description="Most apps set these before they go live: mail, the app’s name and address."
                    action={
                        links && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setAdding(true)}
                            >
                                <Plus aria-hidden="true" />
                                Add the common ones
                            </Button>
                        )
                    }
                >
                    <KeyList
                        name="Common"
                        keys={unset.common.map((item) => item.key)}
                    />
                </Group>
            )}

            {optional.length > 0 && (
                <Collapsible className="border-t">
                    <CollapsibleTrigger className="group flex w-full items-center gap-3 px-5 py-3.5 text-left transition-colors duration-fast hover:bg-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-signal">
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className="type-label">
                                Optional
                                <span className="ml-1.5 font-normal text-muted-foreground tabular-nums">
                                    {optional.length}
                                </span>
                            </span>
                            <span className="type-small text-muted-foreground">
                                Integrations and tuning to set once you use
                                them.
                            </span>
                        </span>
                        <ChevronRight
                            aria-hidden="true"
                            className="size-4 shrink-0 text-muted-foreground transition-transform duration-fast group-data-[state=open]:rotate-90"
                        />
                    </CollapsibleTrigger>
                    <CollapsibleContent className="flex flex-col gap-4 px-5 pt-1 pb-5">
                        {unset.withoutDefault.length > 0 && (
                            <KeyList
                                label={
                                    unset.defaultsKnown
                                        ? 'No default in your code'
                                        : 'Read by your code'
                                }
                                keys={unset.withoutDefault}
                            />
                        )}
                        {unset.withDefault.length > 0 && (
                            <Collapsible className="flex flex-col gap-2">
                                <CollapsibleTrigger className="group -mx-1 flex w-fit items-center gap-1.5 rounded-md px-1 type-small text-muted-foreground transition-colors duration-fast hover:text-foreground focus-visible:outline-2 focus-visible:outline-signal">
                                    <ChevronRight
                                        aria-hidden="true"
                                        className="size-3.5 shrink-0 transition-transform duration-fast group-data-[state=open]:rotate-90"
                                    />
                                    Have a default in your code{' '}
                                    <span className="tabular-nums">
                                        ({unset.withDefault.length})
                                    </span>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <KeyList
                                        name="Have a default in your code"
                                        keys={unset.withDefault}
                                        quiet
                                    />
                                </CollapsibleContent>
                            </Collapsible>
                        )}
                    </CollapsibleContent>
                </Collapsible>
            )}

            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-t bg-recessed px-5 py-3 type-small text-muted-foreground">
                <span>Found by the build in your code.</span>
                <LearnMore page="projects/variables#settings-your-code-reads">
                    How variables work
                </LearnMore>
            </div>

            {route && adding && (
                <CommonVariablesDialog
                    open
                    onOpenChange={setAdding}
                    route={route}
                    common={unset.common}
                />
            )}
        </section>
    );
}

function GroupChip({
    label,
    count,
    tone,
}: {
    label: string;
    count: number;
    tone?: 'ok' | 'warning';
}) {
    return (
        <li className="inline-flex h-7 items-center gap-1.5 rounded-full border px-2.5 type-small">
            {tone === 'warning' && (
                <TriangleAlert
                    aria-hidden="true"
                    className="size-3.5 text-status-progress"
                />
            )}
            {tone === 'ok' && (
                <Check aria-hidden="true" className="size-3.5 text-status-ok" />
            )}
            <span className="text-muted-foreground">{label}</span>
            <span className="font-medium tabular-nums">
                {count === 0 ? 'none' : count}
            </span>
        </li>
    );
}

function Group({
    title,
    description,
    action,
    children,
}: {
    title: string;
    description: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-3 border-t px-5 py-4">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-label">{title}</span>
                    <span className="max-w-[60ch] type-small text-muted-foreground">
                        {description}
                    </span>
                </div>
                {action}
            </div>
            {children}
        </div>
    );
}

function KeyList({
    keys,
    label,
    name = label,
    quiet = false,
}: {
    keys: string[];
    /** Shown above the chips. */
    label?: string;
    /** The list's accessible name (defaults to the label). */
    name?: string;
    quiet?: boolean;
}) {
    const [query, setQuery] = useState('');
    const [expanded, setExpanded] = useState(false);
    const shown = visibleKeys(keys, { query, expanded });
    const searchable = keys.length > SEARCH_FROM;

    return (
        <div className="flex flex-col gap-2">
            {label && (
                <span className="type-small text-muted-foreground">
                    {label}{' '}
                    <span className="tabular-nums">({keys.length})</span>
                </span>
            )}
            {searchable && (
                <div className="relative max-w-xs">
                    <Search
                        aria-hidden="true"
                        className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                    />
                    <Input
                        type="search"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={`Search ${keys.length} names`}
                        aria-label={`Search ${name ?? 'names'}`}
                        className="h-8 pl-8"
                    />
                </div>
            )}
            <ul className="flex flex-wrap gap-1.5" aria-label={name}>
                {shown.keys.map((key) => (
                    <li
                        key={key}
                        className={cn(
                            'inline-flex h-6 max-w-full items-center rounded-md border px-1.5 type-mono-small',
                            quiet
                                ? 'border-transparent bg-hover text-muted-foreground'
                                : 'bg-card',
                        )}
                    >
                        <span className="truncate">{key}</span>
                    </li>
                ))}
                {shown.hidden > 0 && (
                    <li>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            className="h-6 px-1.5 type-small"
                            onClick={() => setExpanded(true)}
                        >
                            Show all {keys.length}
                        </Button>
                    </li>
                )}
            </ul>
            {query.trim() !== '' && shown.keys.length === 0 && (
                <p className="type-small text-muted-foreground">
                    No name contains “{query.trim()}”.
                </p>
            )}
        </div>
    );
}
