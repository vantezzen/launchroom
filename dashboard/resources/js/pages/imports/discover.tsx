import { Head, router, useForm, usePage } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { ChannelEvents } from '@/components/channel-events';
import PasswordInput from '@/components/password-input';
import { Callout } from '@/components/patterns/callout';
import { Page } from '@/components/patterns/page';
import { ScopeRows } from '@/components/patterns/scope-rows';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    ConnectedRow,
    missingScopeRows,
} from '@/features/imports/connect-form';
import { DiscoveryProgress } from '@/features/imports/discovery-progress';
import { ImportWizard } from '@/features/imports/import-wizard';
import { tokenNoun } from '@/features/imports/sources';
import { liveReload } from '@/lib/live-reload';
import { channelName } from '@/lib/realtime';
import {
    create,
    discover,
    index as importsIndex,
    show,
} from '@/routes/imports';
import { token as tokenRoute } from '@/routes/imports/sources';
import { index as projectsIndex } from '@/routes/projects';

type Props = App.Data.Imports.Pages.ImportDiscoverPageData;

/**
 * Step 3, Read: launchroom reads the account on the dashboard's server
 * while this page shows what it reads, a rate-limit wait, or why it
 * stopped with the one way on (read again, or paste a new token). The page
 * moves on to Choose by itself when reading is done.
 */
export default function ImportDiscover(props: Props) {
    const { run, option, failure } = props;
    const team = usePage().props.teams?.current?.id;
    const stopped = failure !== null;

    return (
        <>
            <Head title={`Import from ${run.sourceLabel}`} />
            {team && (
                <ChannelEvents
                    channel={channelName('imports', team)}
                    event="import.changed"
                    pollMs={5000}
                    onEvent={(payload) => {
                        if (payload === null || payload.runId === run.id) {
                            liveReload([
                                'run',
                                'phase',
                                'done',
                                'total',
                                'resumeAt',
                                'failure',
                                'error',
                                'missingScopes',
                                'reconnect',
                            ]);
                        }
                    }}
                />
            )}
            <Page size="narrow" className="gap-8">
                <ImportWizard
                    step="read"
                    source={run.sourceKind}
                    summaries={{
                        source: run.sourceLabel,
                        connect: run.account
                            ? `Connected as ${run.account}`
                            : 'Connected',
                    }}
                    onStepSelect={(step) =>
                        router.get(
                            step === 'source'
                                ? create().url
                                : create({ query: { source: run.sourceKind } })
                                      .url,
                        )
                    }
                >
                    {stopped ? (
                        <Stopped {...props} />
                    ) : (
                        <DiscoveryProgress
                            source={run.sourceKind}
                            phase={props.phase}
                            done={props.done}
                            total={props.total}
                            resumeAt={
                                // A Docker host waits for its server, not for a rate limit.
                                run.sourceKind === 'docker_host'
                                    ? null
                                    : props.resumeAt
                            }
                        />
                    )}
                    {!stopped && (
                        <ConnectedRow
                            kind={run.sourceKind}
                            label={option.label}
                            account={run.account}
                            baseUrl={run.source?.baseUrl}
                        />
                    )}
                </ImportWizard>
            </Page>
        </>
    );
}

function Stopped({
    run,
    option,
    failure,
    error,
    reconnect,
    missingScopes,
}: Props) {
    return (
        <div className="flex flex-col gap-5">
            <Callout
                tone={failure === 'rate_limited' ? 'warning' : 'error'}
                title="Reading stopped"
                actions={
                    !reconnect &&
                    run.canUpdate && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    discover(run.id).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <RotateCcw aria-hidden="true" />
                            Read again
                        </Button>
                    )
                }
            >
                {error ??
                    `launchroom couldn't finish reading ${run.sourceLabel}.`}
            </Callout>
            {missingScopes.length > 0 && (
                <ScopeRows
                    title="What the token is missing"
                    rows={missingScopeRows({}, missingScopes)}
                    footnote={option.readOnly}
                />
            )}
            {reconnect && run.source && (
                <Reconnect run={run} option={option} sourceId={run.source.id} />
            )}
        </div>
    );
}

function Reconnect({
    run,
    option,
    sourceId,
}: Pick<Props, 'run' | 'option'> & { sourceId: string }) {
    const form = useForm({ token: '', code: '' });

    return (
        <form
            className="flex flex-col gap-3 rounded-xl bg-recessed px-4 py-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(tokenRoute(sourceId).url, {
                    preserveScroll: true,
                    onSuccess: () => router.visit(show(run.id).url),
                });
            }}
        >
            <div className="flex flex-col gap-1">
                <Label htmlFor="reconnect-token">
                    {option.codeLabel
                        ? option.tokenLabel
                        : `New ${tokenNoun(option)}`}
                </Label>
                <p className="type-small text-muted-foreground">
                    {option.label}, {option.tokenWhere}. Reading picks up where
                    it stopped.
                </p>
            </div>
            <div className="flex flex-col gap-2 sm:flex-row">
                <div className="min-w-0 flex-1">
                    <PasswordInput
                        id="reconnect-token"
                        autoComplete="off"
                        value={form.data.token}
                        onChange={(event) =>
                            form.setData('token', event.target.value)
                        }
                        aria-invalid={form.errors.token ? true : undefined}
                        className="font-mono"
                    />
                </div>
                {option.codeLabel && (
                    <Input
                        id="reconnect-code"
                        aria-label={option.codeLabel}
                        autoComplete="one-time-code"
                        inputMode="numeric"
                        placeholder={option.codeLabel}
                        value={form.data.code}
                        onChange={(event) =>
                            form.setData('code', event.target.value)
                        }
                        aria-invalid={form.errors.code ? true : undefined}
                        className="font-mono sm:max-w-40"
                    />
                )}
                <Button
                    type="submit"
                    disabled={form.processing || form.data.token === ''}
                >
                    {form.processing && <Spinner />}
                    Reconnect {option.label}
                </Button>
            </div>
            {(form.errors.token || form.errors.code) && (
                <p role="alert" className="type-small text-status-error">
                    {form.errors.token ?? form.errors.code}
                </p>
            )}
        </form>
    );
}

ImportDiscover.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
        {
            title: `Import from ${props.run.sourceLabel}`,
            href: show(props.run.id),
        },
    ],
});
