import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { Page } from '@/components/patterns/page';
import { Callout } from '@/components/patterns/callout';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { ConnectForm } from '@/features/imports/connect-form';
import { DockerHostForm } from '@/features/imports/docker-host-form';
import type { ConnectValues } from '@/features/imports/connect-form';
import { ImportWizard } from '@/features/imports/import-wizard';
import { tokenNoun } from '@/features/imports/sources';
import { SourceLogo, SourcePicker } from '@/features/imports/source-picker';
import { create, index as importsIndex } from '@/routes/imports';
import { store as readDockerHost } from '@/routes/imports/docker-hosts';
import { store } from '@/routes/imports/sources';
import { store as runFromSource } from '@/routes/imports/sources/runs';
import { index as projectsIndex } from '@/routes/projects';
import { create as serversCreate } from '@/routes/servers';

type Props = App.Data.Imports.Pages.ImportNewPageData;

/**
 * Import from another platform, steps 1 and 2 (docs/25, docs/notes 04
 * §Synthesis): pick the platform, then connect it. The source is in the
 * URL (`?source=railway`), so Back returns to the tiles. Connecting checks
 * the token on the server and moves on to reading the account.
 */
export default function ImportNew({
    options,
    selected,
    sources,
    canAllowPrivateNetwork,
    hasServer,
    dockerHosts,
}: Props) {
    const option = options.find(
        (entry) => entry.kind === selected && entry.available,
    );
    const form = useForm<ConnectValues & { kind: string }>({
        kind: option?.kind ?? '',
        token: '',
        baseUrl: '',
        allowPrivateNetwork: false,
        keep: false,
        scope: '',
        code: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const pick = (kind: App.Enums.Imports.ImportSourceKind) =>
        router.get(
            create({ query: { source: kind } }).url,
            {},
            { preserveScroll: true },
        );
    const connect = () => {
        form.transform((data) => ({
            kind: option?.kind,
            token: data.token,
            baseUrl: option?.needsBaseUrl ? data.baseUrl : null,
            allowPrivateNetwork: data.allowPrivateNetwork,
            keep: data.keep,
            scope: option?.scopeLabel ? data.scope.trim() || null : null,
            code: option?.codeLabel ? data.code.trim() || null : null,
        }));
        form.post(store().url, { preserveScroll: true });
    };
    const ready =
        option !== undefined &&
        form.data.token.trim() !== '' &&
        (!option.needsBaseUrl || form.data.baseUrl.trim() !== '');
    const kept = sources.filter((source) => source.connected);
    const dockerHost = option?.kind === 'docker_host';
    const hostForm = useForm<{ server: string }>({
        server:
            dockerHosts.find((host) => host.allowedUntil !== null)?.id ??
            dockerHosts[0]?.id ??
            '',
    });
    const host = dockerHosts.find((entry) => entry.id === hostForm.data.server);
    const hostReady = host !== undefined && host.allowedUntil !== null;
    const readHost = () =>
        hostForm.post(readDockerHost().url, { preserveScroll: true });

    return (
        <>
            <Head title="Import from another platform" />
            <Page size="narrow" className="gap-8">
                <ImportWizard
                    step={option ? 'connect' : 'source'}
                    source={option?.kind}
                    summaries={{ source: option?.label }}
                    onStepSelect={() => router.get(create().url)}
                    footer={
                        dockerHost ? (
                            <>
                                <Button
                                    variant="ghost"
                                    asChild
                                    className="mr-auto -ml-3"
                                >
                                    <Link href={create().url}>Back</Link>
                                </Button>
                                <ReasonHint
                                    align="end"
                                    reason={
                                        !hostReady && !hostForm.processing
                                            ? host
                                                ? 'Allow reading on the server first.'
                                                : 'Pick a server first.'
                                            : null
                                    }
                                >
                                    <Button
                                        onClick={readHost}
                                        disabled={
                                            !hostReady || hostForm.processing
                                        }
                                    >
                                        {hostForm.processing && <Spinner />}
                                        Read this server
                                    </Button>
                                </ReasonHint>
                            </>
                        ) : option ? (
                            <>
                                <Button
                                    variant="ghost"
                                    asChild
                                    className="mr-auto -ml-3"
                                >
                                    <Link href={create().url}>Back</Link>
                                </Button>
                                <ReasonHint
                                    align="end"
                                    reason={
                                        !ready && !form.processing
                                            ? option.needsBaseUrl
                                                ? `Add the address and the ${tokenNoun(option)} first.`
                                                : `Paste the ${tokenNoun(option)} first.`
                                            : null
                                    }
                                >
                                    <Button
                                        onClick={connect}
                                        disabled={!ready || form.processing}
                                    >
                                        {form.processing && <Spinner />}
                                        Connect {option.label}
                                    </Button>
                                </ReasonHint>
                            </>
                        ) : undefined
                    }
                >
                    {dockerHost ? (
                        <DockerHostForm
                            hosts={dockerHosts}
                            value={hostForm.data.server || null}
                            onChange={(id) => {
                                hostForm.setData('server', id);
                                hostForm.clearErrors();
                            }}
                            error={hostForm.errors.server}
                        />
                    ) : option ? (
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();

                                if (ready) {
                                    connect();
                                }
                            }}
                        >
                            <ConnectForm
                                option={option}
                                values={form.data}
                                onChange={(values) => {
                                    form.setData({ ...form.data, ...values });
                                    form.clearErrors();
                                }}
                                verifying={form.processing}
                                errors={errors}
                                canAllowPrivateNetwork={canAllowPrivateNetwork}
                            />
                            <button type="submit" hidden />
                        </form>
                    ) : (
                        <div className="flex flex-col gap-6">
                            <div className="flex flex-col gap-1">
                                <h2 className="type-heading">
                                    Pick where your projects run now
                                </h2>
                                <p className="type-body text-muted-foreground">
                                    launchroom copies them into new projects and
                                    leaves the old platform as it is.
                                </p>
                            </div>
                            <SourcePicker
                                options={options}
                                value={null}
                                onChange={pick}
                            />
                            {kept.length > 0 && <KeptSources sources={kept} />}
                        </div>
                    )}
                </ImportWizard>

                {!hasServer && (
                    <Callout
                        title="No server runs apps yet"
                        actions={
                            <Button asChild variant="outline" size="sm">
                                <Link href={serversCreate().url}>
                                    Add a server
                                </Link>
                            </Button>
                        }
                    >
                        You can connect and review now. The import starts once a
                        server can run the apps.
                    </Callout>
                )}
            </Page>
        </>
    );
}

/** Accounts kept connected from an earlier import: start again without a token. */
function KeptSources({
    sources,
}: {
    sources: App.Data.Imports.Pages.ImportSourceData[];
}) {
    return (
        <section
            aria-labelledby="kept-sources"
            className="flex flex-col gap-2.5"
        >
            <h3 id="kept-sources" className="type-small text-muted-foreground">
                Still connected
            </h3>
            <ul className="flex flex-col overflow-hidden rounded-xl border bg-card">
                {sources.map((source) => (
                    <li key={source.id} className="border-b last:border-b-0">
                        <Link
                            href={runFromSource(source.id).url}
                            method="post"
                            as="button"
                            className="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none"
                        >
                            <SourceLogo kind={source.kind} size={32} />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate type-label">
                                    {source.label}
                                </span>
                                <span className="truncate type-small text-muted-foreground">
                                    {source.account ??
                                        source.baseUrl ??
                                        'Connected'}
                                </span>
                            </span>
                            <span className="inline-flex items-center gap-1 type-label text-muted-foreground">
                                Import again
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

ImportNew.layout = {
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
        { title: 'Import from another platform', href: create() },
    ],
};
