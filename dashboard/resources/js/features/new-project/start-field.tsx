import { ChevronRight, GitBranch, Lock, Search } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { MetaLine } from '@/components/patterns/meta-line';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    providerLabel,
    providerLogo,
    repositoryLogo,
} from '@/features/git/providers';
import { plural, shortAge } from '@/lib/format';
import { cn } from '@/lib/utils';
import { edit as gitSettings } from '@/routes/git';
import { imageLogo } from './image-logo';
import { parseImageReference } from './image-reference';
import { failureMessage, useRepositories } from './queries';
import { isAddress, repositoryName, startResults } from './start-results';
import type { StartGroup, StartResult } from './start-results';
import { useAddress } from './use-address';
import type { CheckedRepository } from './use-address';

type Repository = App.Data.Git.GitRepositoryData;
type Template = App.Data.Templates.TemplateSummaryData;

const PROVIDER_NAME: Record<string, string> = {
    github: 'GitHub',
    gitlab: 'GitLab',
    codeberg: 'Codeberg',
    git: 'a git server',
};

/** The repository's place in one phrase: through a connection, or public. */
function whereItLives(result: CheckedRepository): string {
    const repository = result.repository;
    const place = PROVIDER_NAME[result.provider] ?? 'a git server';

    if (!repository || (repository.provider === 'git' && !repository.private)) {
        return `Public on ${place}`;
    }

    return repository.private
        ? `Private on ${place}, through ${result.via ?? 'your connection'}`
        : `Your repository on ${place}`;
}

/** What a template sets up, in the recommendation's words. */
function setsUp(template: Template): string {
    if (
        template.preview.services.some((service) => service.kind === 'database')
    ) {
        return 'its database and secrets';
    }

    return template.preview.volumes > 0
        ? 'its storage and secrets'
        : 'its settings and secrets';
}

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

/**
 * New project's one field (docs/08 §13.2). Words search the team's
 * repositories and the templates; an address (git URL, image with a tag or
 * registry) is read and continues with its own button. A combobox: the
 * arrow keys move through the list below, Enter opens the marked row.
 */
export function StartField({
    connected,
    templates,
    initialValue = '',
    justConnected = false,
    accessUrl,
    canConnectGit,
    onRepository,
    onTemplate,
    onImage,
    onConnect,
    onAddressChange,
}: {
    /** Whether a git provider is connected, so there are repositories to list. */
    connected: boolean;
    templates: Template[];
    initialValue?: string;
    /** Back from connecting GitHub: says so, and lists the repositories under an address too. */
    justConnected?: boolean;
    /** Where the GitHub App gets access to more repositories. */
    accessUrl: string | null;
    canConnectGit: boolean;
    onRepository: (repository: Repository, branch: string | null) => void;
    onTemplate: (template: Template) => void;
    onImage: (image: string) => void;
    onConnect: () => void;
    /** The repository address in the field once it is complete, to come back to. */
    onAddressChange: (address: string | null) => void;
}) {
    const id = useId();
    const input = useRef<HTMLInputElement>(null);
    const [value, setValue] = useState(initialValue);
    const direct = isAddress(value);
    const words = direct ? '' : value.trim();
    const address = useAddress(value, direct);
    const repositories = useRepositories(words, connected);
    const list = repositories.data ?? null;
    const groups = useMemo<StartGroup[]>(
        () =>
            direct && !justConnected
                ? []
                : words === ''
                  ? [
                        {
                            id: 'repositories',
                            label: 'Repositories',
                            results: (list ?? []).map((repository) => ({
                                kind: 'repository',
                                id: `repository-${repository.id}`,
                                repository,
                            })),
                        },
                    ]
                  : startResults(words, list ?? [], templates),
        [direct, justConnected, words, list, templates],
    );
    const results = groups.flatMap((group) => group.results);
    const [marked, setMarked] = useState<string | null>(null);
    // The first match is marked while searching; it stays marked when more arrive.
    const active =
        results.find((result) => result.id === marked) ??
        (words === '' ? null : (results[0] ?? null));
    const template = address.result?.template
        ? (templates.find((item) => item.id === address.result?.template) ??
          null)
        : null;
    const reachable = address.parsed.ok
        ? `https://${address.parsed.fullName}`
        : null;

    useEffect(() => {
        onAddressChange(reachable);
        // The callback only stores the address.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reachable]);

    // Ready to type, except where focus opens the on-screen keyboard over the page.
    useEffect(() => {
        if (!window.matchMedia('(pointer: coarse)').matches) {
            input.current?.focus({ preventScroll: true });
        }

        const onKey = (event: KeyboardEvent) => {
            if (
                event.key === '/' &&
                !event.metaKey &&
                !event.ctrlKey &&
                !event.altKey &&
                !isTyping(event.target)
            ) {
                event.preventDefault();
                input.current?.focus();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const open = (result: StartResult) => {
        if (result.kind === 'repository') {
            if (!result.repository.archived) {
                onRepository(
                    result.repository,
                    result.repository.defaultBranch,
                );
            }
        } else if (result.kind === 'template') {
            onTemplate(result.template);
        } else if (result.kind === 'image') {
            onImage(result.image);
        } else {
            setValue(result.address);
            input.current?.focus();
        }
    };

    const build = async () => {
        const added = await address.add();

        if (added) {
            onRepository(added.repository, added.branch);
        }
    };

    const submit = async () => {
        if (active) {
            open(active);

            return;
        }

        if (!direct) {
            return;
        }

        if (address.isImage) {
            onImage(value.trim());

            return;
        }

        if (address.phase === 'checking' || address.phase === 'adding') {
            return;
        }

        if (template) {
            onTemplate(template);

            return;
        }

        const checked = address.result ?? (await address.check());

        // A known app that was just found: the choice appears instead.
        if (checked && checked.problem === null && !checked.template) {
            await build();
        }
    };

    const move = (step: number) => {
        const at = active === null ? -1 : results.indexOf(active);
        const next =
            results[
                at === -1 && step < 0
                    ? results.length - 1
                    : (at + step + results.length) % results.length
            ];

        if (next) {
            setMarked(next.id);
            document
                .getElementById(`${id}-${next.id}`)
                ?.scrollIntoView({ block: 'nearest' });
        }
    };

    const status = direct
        ? addressStatus(address, template)
        : words !== '' && results.length === 0 && !repositories.isFetching
          ? {
                tone: null,
                text: (
                    <span>
                        {connected
                            ? 'No repository or template with this name.'
                            : 'No template with this name.'}{' '}
                        Paste a git URL or an image such as{' '}
                        <code className="type-mono-small text-foreground">
                            nginx:alpine
                        </code>
                        .
                    </span>
                ),
            }
          : null;
    const failed = status?.tone === 'error';
    const access = address.result?.access ?? null;
    const mark = !direct
        ? null
        : address.isImage
          ? imageLogo(address.image)
          : (address.parsed.provider ?? 'git');
    const usable =
        address.isImage ||
        (address.parsed.ok && (address.result?.problem ?? null) === null);
    const listed = groups.some((group) => group.results.length > 0);
    const loading = connected && list === null && !repositories.isError;
    const showList =
        (!direct || justConnected) && (listed || (words === '' && connected));

    return (
        <div className="flex min-w-0 flex-col">
            <div
                className={cn(
                    'overflow-hidden rounded-[14px] border border-border-strong bg-card shadow-card transition-[border-color,box-shadow] duration-fast',
                    'has-[input:focus-visible]:border-transparent has-[input:focus-visible]:ring-2 has-[input:focus-visible]:ring-signal',
                    failed &&
                        'border-status-error has-[input:focus-visible]:ring-status-error',
                )}
            >
                <form
                    role="search"
                    aria-label="Repository, template or image"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void submit();
                    }}
                    className="group/field flex min-h-16 flex-wrap items-center gap-x-3 pr-2.5 pl-4"
                >
                    <span
                        aria-hidden="true"
                        className="flex size-8 shrink-0 items-center justify-center"
                    >
                        {mark ? (
                            <Logo
                                key={mark}
                                kind={mark}
                                size={32}
                                decorative
                                className="animate-enter"
                            />
                        ) : (
                            <Search className="size-[18px] text-muted-foreground" />
                        )}
                    </span>
                    <input
                        ref={input}
                        type="text"
                        role="combobox"
                        aria-label="Repository, git URL, Docker image or template"
                        aria-autocomplete="list"
                        aria-expanded={showList && listed}
                        aria-controls={`${id}-results`}
                        aria-activedescendant={
                            active ? `${id}-${active.id}` : undefined
                        }
                        aria-invalid={failed || undefined}
                        aria-describedby={`${id}-status`}
                        autoComplete="off"
                        autoCapitalize="off"
                        autoCorrect="off"
                        spellCheck={false}
                        value={value}
                        onChange={(event) => {
                            setValue(event.target.value);
                            setMarked(null);
                        }}
                        onKeyDown={(event) => {
                            if (
                                results.length > 0 &&
                                (event.key === 'ArrowDown' ||
                                    event.key === 'ArrowUp')
                            ) {
                                event.preventDefault();
                                move(event.key === 'ArrowDown' ? 1 : -1);
                            } else if (event.key === 'Escape' && value !== '') {
                                event.preventDefault();
                                setValue('');
                                setMarked(null);
                            }
                        }}
                        placeholder="Repository, URL, image or template"
                        className={cn(
                            'h-16 min-w-0 flex-1 bg-transparent text-foreground outline-none placeholder:text-muted-foreground',
                            direct
                                ? 'font-mono text-[14px] sm:text-[15px]'
                                : 'text-[16px]',
                        )}
                    />
                    {value === '' && (
                        <kbd
                            aria-hidden="true"
                            className="hidden h-5 min-w-5 items-center justify-center rounded-[5px] border px-1.5 text-[11px] text-muted-foreground sm:inline-flex"
                        >
                            /
                        </kbd>
                    )}
                    {!direct && active && words !== '' && (
                        <kbd
                            aria-hidden="true"
                            className="hidden h-5 min-w-5 items-center justify-center rounded-[5px] border px-1.5 text-[11px] text-muted-foreground sm:inline-flex"
                        >
                            ↵
                        </kbd>
                    )}
                    {direct &&
                        (failed ? (
                            access !== null && (
                                <AccessButton
                                    access={access}
                                    accessUrl={accessUrl}
                                    canConnectGit={canConnectGit}
                                    onConnect={onConnect}
                                />
                            )
                        ) : usable ? (
                            <Button
                                type="submit"
                                disabled={address.phase === 'adding'}
                                className="shrink-0"
                            >
                                {address.phase === 'adding' && <Spinner />}
                                {template ? 'Use template' : 'Continue'}
                            </Button>
                        ) : null)}
                </form>

                {justConnected && list !== null && words === '' && (
                    <p
                        role="status"
                        className="flex items-center gap-2 border-t bg-recessed px-4 py-2.5 type-small text-foreground"
                    >
                        <StatusIcon state="active" />
                        {list.length > 0
                            ? `GitHub connected, ${plural(list.length, 'repository', 'repositories')}`
                            : 'GitHub connected'}
                    </p>
                )}

                {words === '' &&
                    connected &&
                    !direct &&
                    repositories.isError && (
                        <p
                            role="alert"
                            className="flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3 type-body text-status-error"
                        >
                            {failureMessage(
                                repositories.error,
                                'The repositories didn’t load.',
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => void repositories.refetch()}
                            >
                                Try again
                            </Button>
                        </p>
                    )}

                {showList && loading && words === '' && <LoadingRows />}

                {words === '' && !direct && list?.length === 0 && (
                    <div className="flex flex-col items-center gap-3 border-t px-4 py-6 text-center type-body text-muted-foreground">
                        {accessUrl
                            ? 'Choose the repositories launchroom can read.'
                            : 'No repositories yet.'}
                        {accessUrl && (
                            <Button asChild>
                                <a href={accessUrl}>
                                    <GitHubMark />
                                    Choose repositories
                                </a>
                            </Button>
                        )}
                    </div>
                )}

                {showList && listed && (
                    <div
                        id={`${id}-results`}
                        role="listbox"
                        aria-label={
                            words === '' ? 'Repositories' : 'Search results'
                        }
                        className="max-h-[400px] overflow-y-auto border-t"
                    >
                        {groups.map((group) => (
                            <div
                                key={group.id}
                                role="group"
                                aria-label={group.label}
                                className="border-t first:border-t-0"
                            >
                                {words !== '' && (
                                    <p
                                        aria-hidden="true"
                                        className="px-4 pt-3 pb-1 type-small text-muted-foreground"
                                    >
                                        {group.label}
                                    </p>
                                )}
                                <div className="divide-y">
                                    {group.results.map((result) => (
                                        <ResultRow
                                            key={result.id}
                                            id={`${id}-${result.id}`}
                                            result={result}
                                            active={result === active}
                                            onOpen={() => open(result)}
                                        />
                                    ))}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                {words === '' && !direct && connected && list !== null && (
                    <Accounts
                        repositories={list}
                        canConnectGit={canConnectGit}
                        accessUrl={accessUrl}
                    />
                )}
            </div>

            <div
                id={`${id}-status`}
                aria-live="polite"
                className={cn(
                    'flex items-start gap-2 px-1 type-small text-muted-foreground',
                    status && 'mt-2.5 min-h-5',
                )}
            >
                {status && (
                    <>
                        {status.tone !== null && (
                            <span className="flex h-4 shrink-0 items-center">
                                {status.tone === 'busy' ? (
                                    <Spinner className="size-3.5" />
                                ) : (
                                    <StatusIcon
                                        state={
                                            status.tone === 'error'
                                                ? 'failed'
                                                : status.tone === 'warning'
                                                  ? 'warning'
                                                  : 'active'
                                        }
                                    />
                                )}
                            </span>
                        )}
                        <div
                            className={cn(
                                'min-w-0 flex-1',
                                failed && 'text-status-error',
                            )}
                        >
                            {status.text}
                        </div>
                        {template && address.result?.problem === null && (
                            <button
                                type="button"
                                disabled={address.phase === 'adding'}
                                onClick={() => void build()}
                                className="shrink-0 rounded-sm type-label text-foreground underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                Build from source
                            </button>
                        )}
                    </>
                )}
                {!direct && words !== '' && results.length > 0 && (
                    <span className="sr-only">
                        {plural(results.length, 'result')}
                    </span>
                )}
            </div>
        </div>
    );
}

function addressStatus(
    address: ReturnType<typeof useAddress>,
    template: Template | null,
): {
    tone: 'busy' | 'ok' | 'warning' | 'error' | null;
    text: ReactNode;
} | null {
    if (address.isImage) {
        const check = address.inspection;

        if (check === null) {
            return address.readingImage
                ? { tone: 'busy', text: 'Reading the image' }
                : null;
        }

        return check.status === 'found'
            ? {
                  tone: 'ok',
                  text: (
                      <MetaLine>
                          {`${check.private ? 'Private' : 'Public'} on ${check.registryLabel}`}
                          {check.port !== null
                              ? `Port ${check.port}`
                              : 'No port declared'}
                      </MetaLine>
                  ),
              }
            : {
                  // The next page has the field for the image and the way to sign in.
                  tone: check.status === 'not_found' ? 'error' : 'warning',
                  text: check.message,
              };
    }

    if (!address.parsed.ok) {
        return { tone: 'error', text: address.parsed.error };
    }

    const problem = address.failure ?? address.result?.problem ?? null;

    if (problem !== null) {
        return { tone: 'error', text: problem };
    }

    if (address.phase === 'adding') {
        return { tone: 'busy', text: 'Opening the repository' };
    }

    if (address.result === null) {
        return { tone: 'busy', text: 'Checking the repository' };
    }

    if (template) {
        return {
            tone: 'ok',
            text: `${template.name} has a template with ${setsUp(template)}.`,
        };
    }

    return {
        tone: 'ok',
        text: (
            <MetaLine>
                {whereItLives(address.result)}
                <span className="inline-flex items-center gap-1">
                    <GitBranch aria-hidden="true" className="size-3.5" />
                    {address.result.branch ?? address.result.defaultBranch}
                </span>
                {address.result.pushes === 'webhook'
                    ? 'Every push deploys right away'
                    : 'New commits deploy within a minute'}
            </MetaLine>
        ),
    };
}

/** The way to a repository launchroom can't read yet. */
function AccessButton({
    access,
    accessUrl,
    canConnectGit,
    onConnect,
}: {
    access: string;
    accessUrl: string | null;
    canConnectGit: boolean;
    onConnect: () => void;
}) {
    if (access === 'github-access' && accessUrl) {
        return (
            <Button variant="outline" asChild className="shrink-0">
                <a href={accessUrl}>
                    <GitHubMark />
                    Choose repositories
                </a>
            </Button>
        );
    }

    if (!canConnectGit) {
        return null;
    }

    return access === 'connect-github' ? (
        <Button
            type="button"
            variant="outline"
            className="shrink-0"
            onClick={onConnect}
        >
            <GitHubMark />
            Connect GitHub
        </Button>
    ) : (
        <Button variant="outline" asChild className="shrink-0">
            <a href={gitSettings().url}>Connect a git server</a>
        </Button>
    );
}

export function GitHubMark() {
    return (
        <Logo
            kind="github"
            size={20}
            decorative
            className="border-0 bg-transparent text-current shadow-none"
        />
    );
}

function LoadingRows() {
    return (
        <div
            role="status"
            aria-label="Loading repositories"
            className="animate-skeleton-in divide-y border-t"
        >
            {[0, 1, 2, 3, 4].map((row) => (
                <span key={row} className="flex items-center gap-3 px-4 py-3">
                    <span className="size-8 rounded-[9px] bg-hover" />
                    <span className="h-3 w-40 rounded bg-hover" />
                </span>
            ))}
        </div>
    );
}

function ResultRow({
    id,
    result,
    active,
    onOpen,
}: {
    id: string;
    result: StartResult;
    active: boolean;
    onOpen: () => void;
}) {
    const disabled = result.kind === 'repository' && result.repository.archived;

    return (
        <div
            id={id}
            role="option"
            aria-selected={active}
            aria-disabled={disabled || undefined}
            // Keeps the focus, and with it the keyboard, in the field.
            onMouseDown={(event) => event.preventDefault()}
            onClick={onOpen}
            className={cn(
                'flex items-center gap-3 px-4 py-3 transition-colors duration-fast',
                disabled
                    ? 'cursor-not-allowed opacity-50'
                    : 'cursor-pointer hover:bg-hover',
                active && 'bg-hover',
            )}
        >
            <ResultContent result={result} />
            <ChevronRight
                aria-hidden="true"
                className="size-4 shrink-0 text-faint"
            />
        </div>
    );
}

function ResultContent({ result }: { result: StartResult }) {
    if (result.kind === 'repository') {
        const { repository } = result;
        const shown = repositoryName(repository);
        const cut = shown.lastIndexOf('/') + 1;

        return (
            <>
                <Logo
                    kind={repositoryLogo(
                        repository.serverKind,
                        repository.fullName,
                    )}
                    size={32}
                    name={providerLabel(repository.provider)}
                />
                <span className="flex min-w-0 flex-1 items-center gap-1.5 type-label">
                    <span className="truncate">
                        <span className="font-normal text-muted-foreground">
                            {shown.slice(0, cut)}
                        </span>
                        {shown.slice(cut)}
                    </span>
                    {repository.private && (
                        <Lock
                            aria-label="Private"
                            className="size-3 shrink-0 text-muted-foreground"
                        />
                    )}
                </span>
                <span className="shrink-0 type-small text-muted-foreground">
                    {repository.archived
                        ? 'Archived'
                        : repository.pushedAt
                          ? `Pushed ${shortAge(repository.pushedAt)}`
                          : (repository.defaultBranch ?? '')}
                </span>
            </>
        );
    }

    if (result.kind === 'template') {
        const { template } = result;

        return (
            <>
                <Logo
                    kind={template.logo}
                    name={template.name}
                    size={32}
                    decorative
                />
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="truncate type-label">{template.name}</span>
                    <span className="truncate type-small text-muted-foreground">
                        {template.tagline}
                    </span>
                </span>
                <span className="hidden shrink-0 type-small text-muted-foreground sm:inline">
                    Template
                </span>
            </>
        );
    }

    return (
        <>
            <Logo
                kind={
                    result.kind === 'image'
                        ? imageLogo(parseImageReference(result.image))
                        : 'github'
                }
                size={32}
                decorative
            />
            <span className="min-w-0 flex-1 truncate type-mono">
                {result.kind === 'image' ? result.name : result.path}
            </span>
            <span className="shrink-0 type-small text-muted-foreground">
                {result.kind === 'image' ? 'Docker image' : 'Public repository'}
            </span>
        </>
    );
}

/** The accounts the listed repositories come from, and the way to add one. */
function Accounts({
    repositories,
    canConnectGit,
    accessUrl,
}: {
    repositories: Repository[];
    canConnectGit: boolean;
    accessUrl: string | null;
}) {
    const accounts = [
        ...new Map(
            repositories
                .filter((repository) => repository.provider !== 'git')
                .map((repository) => {
                    const name =
                        repository.connectionName ??
                        repository.fullName.split('/')[0];

                    return [
                        `${repository.serverKind} ${name}`,
                        { name, logo: providerLogo(repository.serverKind) },
                    ];
                }),
        ).values(),
    ];

    // The cards under the field connect the first one.
    if (accounts.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t bg-recessed px-4 py-2.5 type-small text-muted-foreground">
            {accounts.slice(0, 3).map((account) => (
                <span
                    key={`${account.logo} ${account.name}`}
                    className="inline-flex min-w-0 items-center gap-1.5"
                >
                    <Logo
                        kind={account.logo}
                        size={20}
                        decorative
                        className="-mx-0.5 border-0 bg-transparent shadow-none"
                    />
                    <span className="truncate">{account.name}</span>
                </span>
            ))}
            {accounts.length > 3 && <span>and {accounts.length - 3} more</span>}
            <span className="flex-1" />
            {canConnectGit && (
                <a
                    href={accessUrl ?? gitSettings().url}
                    className="type-label text-foreground underline-offset-4 hover:underline"
                >
                    Connect another account
                </a>
            )}
        </div>
    );
}
