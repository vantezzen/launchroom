import { useForm } from '@inertiajs/react';
import { ArrowRight, Plus, SlidersHorizontal, X } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import domainRoutes from '@/routes/projects/domains';
import { RedirectFields } from './add-domain-dialog';
import {
    headerNameProblem,
    headerValueProblem,
    normalizeAllowFrom,
    pathPrefixProblem,
    redirectUrlProblem,
} from './routing-rules';

type Domain = App.Data.Canvas.DomainData;
type Options = App.Data.Domains.RoutingOptionsData;
type Route = [project: string, environment: string, service: string];

export type RoutingDraft = {
    targetPort: number | null;
    /** The form edits text: a header without a value is ''. */
    headers: { name: string; value: string }[];
    allowFrom: string[];
    paths: App.Data.Domains.DomainPathData[];
    redirect: App.Data.Domains.DomainRedirectData | null;
};

export function draftOf(domain: Domain): RoutingDraft {
    return {
        targetPort: domain.targetPort,
        headers: domain.headers.map((header) => ({
            name: header.name,
            value: header.value ?? '',
        })),
        allowFrom: [...domain.allowFrom],
        paths: domain.paths.map((path) => ({ ...path })),
        redirect: domain.redirect ? { ...domain.redirect } : null,
    };
}

/**
 * The problems the browser can see before saving, keyed like the server's.
 * `quietEmpty` leaves out fields nobody has typed in yet (a row just added).
 */
export function draftProblems(
    draft: RoutingDraft,
    quietEmpty = false,
): Record<string, string> {
    const problems: Record<string, string> = {};
    const add = (key: string, problem: string | null, value: string) => {
        if (problem !== null && !(quietEmpty && value.trim() === '')) {
            problems[key] = problem;
        }
    };
    const prefixes = new Set<string>();

    draft.paths.forEach((path, index) => {
        const key = path.prefix.trim().toLowerCase();
        add(
            `paths.${index}.prefix`,
            pathPrefixProblem(path.prefix) ??
                (prefixes.has(key) ? 'This path already has a rule.' : null),
            path.prefix,
        );
        prefixes.add(key);
        add(
            `paths.${index}.service`,
            path.service === '' ? 'Choose the service that answers.' : null,
            path.service,
        );
    });

    const names = new Set<string>();

    draft.headers.forEach((header, index) => {
        const key = header.name.trim().toLowerCase();
        add(
            `headers.${index}.name`,
            headerNameProblem(header.name) ??
                (names.has(key) ? 'This header is already set above.' : null),
            header.name,
        );
        names.add(key);
        add(`headers.${index}.value`, headerValueProblem(header.value), 'x');
    });

    draft.allowFrom.forEach((entry, index) => {
        const result = normalizeAllowFrom(entry);
        add(
            `allowFrom.${index}`,
            'problem' in result ? result.problem : null,
            entry,
        );
    });

    if (draft.redirect) {
        add(
            'redirect.url',
            redirectUrlProblem(draft.redirect.url),
            draft.redirect.url,
        );
    }

    return problems;
}

/** What a domain's routing does, as short facts for the card. */
export function routingFacts(
    domain: Domain,
    options: Options | null,
): string[] {
    const name = (id: string) =>
        options?.services.find((service) => service.id === id)?.name ??
        'a removed service';
    const facts: string[] = [];

    if (domain.targetPort !== null) {
        facts.push(`Port ${domain.targetPort}`);
    }

    for (const path of domain.paths) {
        facts.push(`${path.prefix} to ${name(path.service)}`);
    }

    if (domain.headers.length > 0) {
        facts.push(
            domain.headers.length === 1
                ? `Header ${domain.headers[0].name}`
                : `${domain.headers.length} response headers`,
        );
    }

    if (domain.allowFrom.length > 0) {
        facts.push(
            domain.allowFrom.length === 1
                ? `Only ${domain.allowFrom[0]}`
                : `Only ${domain.allowFrom.length} networks`,
        );
    }

    return facts;
}

/**
 * The routing row at the bottom of a domain card: what it does in a few
 * facts, and Edit routing.
 */
export function RoutingRow({
    domain,
    options,
    canUpdate,
    onEdit,
}: {
    domain: Domain;
    options: Options | null;
    canUpdate: boolean;
    onEdit: () => void;
}) {
    const facts = routingFacts(domain, options);

    return (
        <div
            data-setting="domain-routing"
            className="flex flex-wrap items-center justify-between gap-3 border-t px-5 py-3"
        >
            <span className="flex min-w-0 flex-col gap-1">
                <span className="type-body">Routing</span>
                {facts.length === 0 ? (
                    <span className="type-small text-muted-foreground">
                        Every request goes to this service on its main port.
                    </span>
                ) : (
                    <span className="flex flex-wrap gap-1.5">
                        {facts.map((fact) => (
                            <span
                                key={fact}
                                className="inline-flex h-6 items-center rounded-md bg-hover px-2 type-mono-small [overflow-wrap:anywhere]"
                            >
                                {fact}
                            </span>
                        ))}
                    </span>
                )}
            </span>
            {canUpdate && (
                <Button variant="outline" size="sm" onClick={onEdit}>
                    <SlidersHorizontal /> Edit routing
                </Button>
            )}
        </div>
    );
}

function Group({
    title,
    description,
    children,
    action,
}: {
    title: string;
    description: ReactNode;
    children?: ReactNode;
    action?: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-3 border-t pt-5 first:border-t-0 first:pt-0">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <h3 className="type-label">{title}</h3>
                    <p className="type-small text-muted-foreground">
                        {description}
                    </p>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

function RemoveButton({
    label,
    onClick,
}: {
    label: string;
    onClick: () => void;
}) {
    return (
        <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            aria-label={label}
            onClick={onClick}
            className="shrink-0"
        >
            <X />
        </Button>
    );
}

function AddButton({
    children,
    onClick,
    disabled,
    limit,
}: {
    children: ReactNode;
    onClick: () => void;
    disabled: boolean;
    limit: number;
}) {
    return (
        <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={onClick}
            disabled={disabled}
            title={disabled ? `Up to ${limit}` : undefined}
        >
            <Plus /> {children}
        </Button>
    );
}

/**
 * The routing form (D127): a redirect domain's target, or the port, path
 * rules, response headers and allowed networks of a serving domain. Pure
 * (state comes in), so the gallery renders every state of it.
 */
export function RoutingFields({
    domain,
    options,
    draft,
    onChange,
    errors,
}: {
    domain: Domain;
    options: Options;
    draft: RoutingDraft;
    onChange: (draft: RoutingDraft) => void;
    errors: Record<string, string | undefined>;
}) {
    const set = (patch: Partial<RoutingDraft>) =>
        onChange({ ...draft, ...patch });
    const { limits } = options;
    const main = options.mainPort;

    if (draft.redirect) {
        const redirect = draft.redirect;

        return (
            <div className="flex flex-col gap-6">
                <Group
                    title="Redirect"
                    description={`Visitors of ${domain.hostname} go to this address.`}
                >
                    <RedirectFields
                        idPrefix={`routing-${domain.id}`}
                        value={redirect}
                        onChange={(value) => set({ redirect: value })}
                        errors={{
                            url: errors['redirect.url'],
                            status: errors['redirect.status'],
                        }}
                    />
                </Group>
                <HeadersGroup
                    draft={draft}
                    set={set}
                    errors={errors}
                    limit={limits.headers}
                />
                <AllowGroup
                    domain={domain}
                    draft={draft}
                    set={set}
                    errors={errors}
                    limit={limits.allowFrom}
                />
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <Group
                title="Port"
                description="Use another port of this service for this domain, such as an admin console. The generated address stays on the main port."
            >
                <Select
                    value={String(draft.targetPort ?? 'main')}
                    onValueChange={(value) =>
                        set({
                            targetPort: value === 'main' ? null : Number(value),
                        })
                    }
                >
                    <SelectTrigger className="w-full sm:w-72" aria-label="Port">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="main">
                            {main === null
                                ? 'Main port'
                                : `Main port (${main})`}
                        </SelectItem>
                        {options.ports
                            .filter((port) => port !== main)
                            .map((port) => (
                                <SelectItem key={port} value={String(port)}>
                                    Port {port}
                                </SelectItem>
                            ))}
                    </SelectContent>
                </Select>
                {options.ports.filter((port) => port !== main).length === 0 && (
                    <p className="type-small text-muted-foreground">
                        This service declares no other port. Ports appear here
                        when the image exposes them or Deploy settings name
                        them.
                    </p>
                )}
                <InputError message={errors.targetPort} />
            </Group>

            <Group
                title="Paths"
                description="Send requests under a path to another service of this environment. Everything else stays here."
                action={
                    <AddButton
                        limit={limits.paths}
                        disabled={
                            draft.paths.length >= limits.paths ||
                            options.services.length === 0
                        }
                        onClick={() =>
                            set({
                                paths: [
                                    ...draft.paths,
                                    {
                                        prefix: '',
                                        service: options.services[0]?.id ?? '',
                                        strip: false,
                                    },
                                ],
                            })
                        }
                    >
                        Add path
                    </AddButton>
                }
            >
                {options.services.length === 0 && draft.paths.length === 0 && (
                    <p className="type-small text-muted-foreground">
                        Paths can go to other services with a port in this
                        environment. This one has none yet.
                    </p>
                )}
                {draft.paths.length > 0 && (
                    <ul className="flex flex-col gap-3">
                        {draft.paths.map((path, index) => {
                            const update = (
                                patch: Partial<App.Data.Domains.DomainPathData>,
                            ) =>
                                set({
                                    paths: draft.paths.map((item, i) =>
                                        i === index
                                            ? { ...item, ...patch }
                                            : item,
                                    ),
                                });
                            const known = options.services.some(
                                (service) => service.id === path.service,
                            );

                            return (
                                <li
                                    key={index}
                                    className="flex flex-col gap-2 rounded-lg border bg-card p-3"
                                >
                                    <div className="flex flex-wrap items-start gap-2">
                                        <div className="flex min-w-36 flex-1 flex-col gap-1">
                                            <Input
                                                aria-label={`Path ${index + 1}`}
                                                value={path.prefix}
                                                placeholder="/api"
                                                spellCheck={false}
                                                autoComplete="off"
                                                className="font-mono"
                                                aria-invalid={Boolean(
                                                    errors[
                                                        `paths.${index}.prefix`
                                                    ],
                                                )}
                                                onChange={(event) =>
                                                    update({
                                                        prefix: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `paths.${index}.prefix`
                                                    ]
                                                }
                                            />
                                        </div>
                                        <ArrowRight
                                            aria-hidden="true"
                                            className="mt-2.5 size-4 shrink-0 text-muted-foreground"
                                        />
                                        <div className="flex min-w-36 flex-1 flex-col gap-1">
                                            <Select
                                                value={path.service}
                                                onValueChange={(service) =>
                                                    update({ service })
                                                }
                                            >
                                                <SelectTrigger
                                                    aria-label={`Service for path ${index + 1}`}
                                                    className="w-full"
                                                >
                                                    <SelectValue placeholder="Service" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {!known &&
                                                        path.service !== '' && (
                                                            <SelectItem
                                                                value={
                                                                    path.service
                                                                }
                                                                disabled
                                                            >
                                                                Removed service
                                                            </SelectItem>
                                                        )}
                                                    {options.services.map(
                                                        (service) => (
                                                            <SelectItem
                                                                key={service.id}
                                                                value={
                                                                    service.id
                                                                }
                                                            >
                                                                {service.name}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                            <InputError
                                                message={
                                                    errors[
                                                        `paths.${index}.service`
                                                    ]
                                                }
                                            />
                                        </div>
                                        <RemoveButton
                                            label={`Remove path ${path.prefix || index + 1}`}
                                            onClick={() =>
                                                set({
                                                    paths: draft.paths.filter(
                                                        (_, i) => i !== index,
                                                    ),
                                                })
                                            }
                                        />
                                    </div>
                                    <label className="flex items-center justify-between gap-3 type-small text-muted-foreground">
                                        <span>
                                            Remove{' '}
                                            {path.prefix.trim() || 'the path'}{' '}
                                            before passing the request on
                                        </span>
                                        <Switch
                                            checked={path.strip}
                                            onCheckedChange={(strip) =>
                                                update({ strip })
                                            }
                                            aria-label={`Strip ${path.prefix || 'the path'}`}
                                        />
                                    </label>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Group>

            <HeadersGroup
                draft={draft}
                set={set}
                errors={errors}
                limit={limits.headers}
            />
            <AllowGroup
                domain={domain}
                draft={draft}
                set={set}
                errors={errors}
                limit={limits.allowFrom}
            />
        </div>
    );
}

type GroupProps = {
    draft: RoutingDraft;
    set: (patch: Partial<RoutingDraft>) => void;
    errors: Record<string, string | undefined>;
    limit: number;
};

function HeadersGroup({ draft, set, errors, limit }: GroupProps) {
    return (
        <Group
            title="Response headers"
            description="Added to every response, such as Cache-Control or CORS headers. An empty value removes that header."
            action={
                <AddButton
                    limit={limit}
                    disabled={draft.headers.length >= limit}
                    onClick={() =>
                        set({
                            headers: [
                                ...draft.headers,
                                { name: '', value: '' },
                            ],
                        })
                    }
                >
                    Add header
                </AddButton>
            }
        >
            {draft.headers.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {draft.headers.map((header, index) => {
                        const update = (
                            patch: Partial<RoutingDraft['headers'][number]>,
                        ) =>
                            set({
                                headers: draft.headers.map((item, i) =>
                                    i === index ? { ...item, ...patch } : item,
                                ),
                            });

                        return (
                            <li
                                key={index}
                                className="flex flex-wrap items-start gap-2"
                            >
                                <div className="flex min-w-36 flex-1 flex-col gap-1">
                                    <Input
                                        aria-label={`Header ${index + 1} name`}
                                        value={header.name}
                                        placeholder="Cache-Control"
                                        spellCheck={false}
                                        autoComplete="off"
                                        className="font-mono"
                                        aria-invalid={Boolean(
                                            errors[`headers.${index}.name`],
                                        )}
                                        onChange={(event) =>
                                            update({ name: event.target.value })
                                        }
                                    />
                                    <InputError
                                        message={
                                            errors[`headers.${index}.name`]
                                        }
                                    />
                                </div>
                                <div className="flex min-w-36 flex-[2] flex-col gap-1">
                                    <Input
                                        aria-label={`Header ${index + 1} value`}
                                        value={header.value}
                                        placeholder="public, max-age=3600"
                                        spellCheck={false}
                                        autoComplete="off"
                                        className="font-mono"
                                        aria-invalid={Boolean(
                                            errors[`headers.${index}.value`],
                                        )}
                                        onChange={(event) =>
                                            update({
                                                value: event.target.value,
                                            })
                                        }
                                    />
                                    <InputError
                                        message={
                                            errors[`headers.${index}.value`]
                                        }
                                    />
                                </div>
                                <RemoveButton
                                    label={`Remove header ${header.name || index + 1}`}
                                    onClick={() =>
                                        set({
                                            headers: draft.headers.filter(
                                                (_, i) => i !== index,
                                            ),
                                        })
                                    }
                                />
                            </li>
                        );
                    })}
                </ul>
            )}
        </Group>
    );
}

function AllowGroup({
    domain,
    draft,
    set,
    errors,
    limit,
}: GroupProps & { domain: Domain }) {
    return (
        <Group
            title="Who can open it"
            description={
                draft.allowFrom.length === 0
                    ? `Anyone on the internet can open ${domain.hostname}. Add networks to let in only those.`
                    : `Only these networks can open ${domain.hostname}. Everyone else gets a page that says so.`
            }
            action={
                <AddButton
                    limit={limit}
                    disabled={draft.allowFrom.length >= limit}
                    onClick={() => set({ allowFrom: [...draft.allowFrom, ''] })}
                >
                    Add network
                </AddButton>
            }
        >
            {draft.allowFrom.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {draft.allowFrom.map((entry, index) => (
                        <li key={index} className="flex items-start gap-2">
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <Input
                                    aria-label={`Network ${index + 1}`}
                                    value={entry}
                                    placeholder="203.0.113.0/24"
                                    spellCheck={false}
                                    autoComplete="off"
                                    className="font-mono"
                                    aria-invalid={Boolean(
                                        errors[`allowFrom.${index}`],
                                    )}
                                    onChange={(event) =>
                                        set({
                                            allowFrom: draft.allowFrom.map(
                                                (item, i) =>
                                                    i === index
                                                        ? event.target.value
                                                        : item,
                                            ),
                                        })
                                    }
                                    onBlur={() => {
                                        const result =
                                            normalizeAllowFrom(entry);

                                        if (
                                            'prefix' in result &&
                                            result.prefix !== entry
                                        ) {
                                            set({
                                                allowFrom: draft.allowFrom.map(
                                                    (item, i) =>
                                                        i === index
                                                            ? result.prefix
                                                            : item,
                                                ),
                                            });
                                        }
                                    }}
                                />
                                <InputError
                                    message={errors[`allowFrom.${index}`]}
                                />
                            </div>
                            <RemoveButton
                                label={`Remove network ${entry || index + 1}`}
                                onClick={() =>
                                    set({
                                        allowFrom: draft.allowFrom.filter(
                                            (_, i) => i !== index,
                                        ),
                                    })
                                }
                            />
                        </li>
                    ))}
                </ul>
            )}
        </Group>
    );
}

/**
 * Edit routing (D126, D127): the form in a dialog, checked in the browser
 * with the protocol grammar, saved through `projects.domains.routing`;
 * the server's errors land on their fields. Applies without a deploy.
 */
export function RoutingDialog({
    domain,
    options,
    route,
    open,
    onOpenChange,
}: {
    domain: Domain;
    options: Options;
    route: Route;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm<RoutingDraft>(draftOf(domain));
    const [attempted, setAttempted] = useState(false);
    const local = draftProblems(form.data);
    const shown: Record<string, string | undefined> = {
        ...(form.errors as Record<string, string | undefined>),
        ...draftProblems(form.data, !attempted),
    };
    const general = (form.errors as Record<string, string | undefined>).general;

    const reset = useEffectEvent(() => {
        form.setData(draftOf(domain));
        form.clearErrors();
        setAttempted(false);
    });

    useEffect(() => {
        if (open) {
            reset();
        }
    }, [open]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (Object.keys(local).length > 0) {
            setAttempted(true);

            return;
        }

        form.transform((data) => ({
            targetPort: data.redirect ? null : data.targetPort,
            headers: data.headers.map((header) => ({
                name: header.name.trim(),
                value: header.value,
            })),
            allowFrom: data.allowFrom.map((entry) => {
                const result = normalizeAllowFrom(entry);

                return 'prefix' in result ? result.prefix : entry.trim();
            }),
            paths: data.redirect
                ? []
                : data.paths.map((path) => ({
                      ...path,
                      prefix: path.prefix.trim(),
                  })),
            ...(data.redirect
                ? {
                      redirect: {
                          ...data.redirect,
                          url: data.redirect.url.trim(),
                      },
                  }
                : {}),
        }));
        form.put(
            domainRoutes.routing({
                project: route[0],
                environment: route[1],
                service: route[2],
                domain: domain.id,
            }).url,
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => onOpenChange(false),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[85dvh] gap-6 overflow-y-auto sm:max-w-2xl">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-1.5">
                        <DialogTitle className="[overflow-wrap:anywhere]">
                            Routing for {domain.hostname}
                        </DialogTitle>
                        <DialogDescription>
                            Saved changes apply without a deploy.{' '}
                            <LearnMore page="projects/domains-and-tls#routing" />
                        </DialogDescription>
                    </div>
                    <RoutingFields
                        domain={domain}
                        options={options}
                        draft={form.data}
                        onChange={(draft) => form.setData(draft)}
                        errors={shown}
                    />
                    <InputError message={general} />
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Save routing
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The routing row and its dialog, for one domain card. */
export function DomainRouting({
    domain,
    options,
    route,
    canUpdate,
}: {
    domain: Domain;
    options: Options;
    route: Route;
    canUpdate: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <RoutingRow
                domain={domain}
                options={options}
                canUpdate={canUpdate}
                onEdit={() => setOpen(true)}
            />
            {canUpdate && (
                <RoutingDialog
                    domain={domain}
                    options={options}
                    route={route}
                    open={open}
                    onOpenChange={setOpen}
                />
            )}
        </>
    );
}
