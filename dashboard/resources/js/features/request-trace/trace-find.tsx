import { Link, router } from '@inertiajs/react';
import { Ban, Eye, ScrollText, Search } from 'lucide-react';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { CopyValue } from '@/components/copy-value';
import { Logo } from '@/components/logo';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { findHref } from './links';
import { aroundWords, localInputValue } from './trace-find-model';

type Find = App.Data.Traces.TraceFindData;

const clock = new Intl.DateTimeFormat(undefined, {
    hour: '2-digit',
    minute: '2-digit',
});

/**
 * "Find a recent request" (docs/23 §6): an address and an optional time.
 * launchroom keeps no log of single requests, so the answer is where to
 * look: the service that answers there, its logs around then, what the
 * firewall recorded and the command that fetches a fresh ray.
 */
export function TraceFindForm({
    initialUrl = '',
    initialAt = null,
}: {
    initialUrl?: string;
    /** ISO time of the last search, shown in the local time input. */
    initialAt?: string | null;
}) {
    const id = useId();
    const [url, setUrl] = useState(initialUrl);
    const [at, setAt] = useState(initialAt ? localInputValue(initialAt) : '');
    const [local, setLocal] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (url.trim() === '') {
            setLocal('Enter the address the request went to.');

            return;
        }

        setLocal(null);
        router.visit(
            findHref(url.trim(), at ? new Date(at).toISOString() : null),
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <form
            onSubmit={submit}
            noValidate
            className="flex flex-col gap-3 sm:flex-row sm:items-end"
        >
            <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                <label htmlFor={`${id}-url`} className="type-label">
                    Address
                </label>
                <Input
                    id={`${id}-url`}
                    value={url}
                    onChange={(event) => {
                        setUrl(event.target.value);
                        setLocal(null);
                    }}
                    placeholder="shop.example.com/checkout"
                    spellCheck={false}
                    autoComplete="off"
                    autoCapitalize="off"
                    inputMode="url"
                    aria-invalid={local ? true : undefined}
                    aria-describedby={local ? `${id}-error` : undefined}
                    className="font-mono text-[13px]"
                />
                {local && (
                    <p
                        id={`${id}-error`}
                        role="alert"
                        className="type-small text-status-error"
                    >
                        {local}
                    </p>
                )}
            </div>
            <div className="flex flex-col gap-1.5 sm:w-52">
                <label htmlFor={`${id}-at`} className="type-label">
                    Around{' '}
                    <span className="text-muted-foreground">(optional)</span>
                </label>
                <Input
                    id={`${id}-at`}
                    type="datetime-local"
                    value={at}
                    onChange={(event) => setAt(event.target.value)}
                    className="tabular-nums"
                />
            </div>
            <Button
                type="submit"
                variant="outline"
                disabled={busy}
                className="sm:self-end"
            >
                <Search aria-hidden="true" />
                Find
            </Button>
        </form>
    );
}

/** The answer to a search: the service, its logs, firewall entries, a fresh ray. */
export function TraceFindResult({
    find,
    input,
}: {
    find: Find | null;
    input: string;
}) {
    if (!find) {
        return (
            <p role="alert" className="type-small text-status-error">
                “{input}” isn’t an address. Enter it like
                shop.example.com/checkout.
            </p>
        );
    }

    const around = aroundWords(find);

    return (
        <div className="flex flex-col divide-y overflow-hidden rounded-xl border bg-card shadow-card">
            {find.service ? (
                <div className="flex flex-col gap-3 p-5 sm:flex-row sm:items-center">
                    <Logo
                        kind={find.service.logo ?? 'service'}
                        name={find.service.name}
                        size={32}
                        decorative
                    />
                    <div className="flex min-w-0 flex-1 flex-col">
                        <span className="type-body">
                            <span className="font-medium">
                                {find.service.name}
                            </span>{' '}
                            answers at{' '}
                            <code className="type-mono break-all">
                                {find.host}
                            </code>
                        </span>
                        <span className="type-small text-muted-foreground">
                            {find.service.projectName} /{' '}
                            {find.service.environmentName}
                        </span>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {find.logsHref && (
                            <Button size="sm" asChild>
                                <Link href={find.logsHref}>
                                    <ScrollText aria-hidden="true" />
                                    Logs {around}
                                </Link>
                            </Button>
                        )}
                        <Button size="sm" variant="outline" asChild>
                            <Link href={find.service.href}>
                                Open {find.service.name}
                            </Link>
                        </Button>
                    </div>
                </div>
            ) : (
                <div className="flex flex-col gap-1 p-5">
                    <p className="type-body">
                        None of your services answers at{' '}
                        <code className="type-mono break-all">{find.host}</code>
                        .
                    </p>
                    <p className="type-small text-muted-foreground">
                        Check the spelling, or add the domain to the service
                        under its Domains settings.
                    </p>
                </div>
            )}

            {find.service && (
                <div className="flex flex-col gap-3 p-5">
                    <h3 className="type-label">
                        {find.firewall.length > 0
                            ? `The firewall stepped in on ${find.firewall.length === 1 ? 'one request' : `${find.firewall.length} requests`} ${around}`
                            : `The firewall blocked nothing on ${find.path} ${around}`}
                    </h3>
                    {find.firewall.length > 0 && (
                        <ul className="flex flex-col divide-y rounded-lg border">
                            {find.firewall.map((event) => (
                                <li key={`${event.requestId}${event.at}`}>
                                    <Link
                                        href={event.logsHref}
                                        className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5 type-small hover:bg-(--hover) focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--signal)"
                                    >
                                        <span className="inline-flex w-28 shrink-0 items-center gap-1.5">
                                            {event.action === 'blocked' ? (
                                                <Ban
                                                    aria-hidden="true"
                                                    className="size-3.5 text-status-error"
                                                />
                                            ) : (
                                                <Eye
                                                    aria-hidden="true"
                                                    className="size-3.5 text-muted-foreground"
                                                />
                                            )}
                                            {event.action === 'blocked'
                                                ? 'Blocked'
                                                : 'Would block'}
                                        </span>
                                        <code className="min-w-0 flex-1 truncate type-mono-small">
                                            <span className="font-medium">
                                                {event.method}
                                            </span>{' '}
                                            {event.path}
                                        </code>
                                        <time
                                            dateTime={event.at}
                                            title={event.at}
                                            className="text-muted-foreground tabular-nums"
                                        >
                                            {clock.format(new Date(event.at))}
                                        </time>
                                        <span className="text-muted-foreground">
                                            Logs
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            <div className="flex flex-col gap-2 p-5">
                <h3 className="type-label">Get a ray for this address now</h3>
                <p className="type-small text-muted-foreground">
                    launchroom doesn’t keep single requests. Run this on your
                    computer and paste its output above, or copy the
                    X-Launchroom-Ray header from your browser’s network tab.
                </p>
                <CopyValue value={find.command} label="command" />
            </div>
        </div>
    );
}
