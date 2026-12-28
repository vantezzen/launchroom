import { Head, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { CopyValue } from '@/components/copy-value';
import InputError from '@/components/input-error';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { AddGitServerForm } from '@/features/git/add-git-server-form';
import { ConnectProviderForm } from '@/features/git/connect-provider-form';
import type { ConnectPreset } from '@/features/git/connect-provider-form';
import { CreateGitHubAppForm } from '@/features/git/create-github-app-form';
import {
    GitConnectionCard,
    needsAction,
    needsHostKeyCheck,
} from '@/features/git/git-connection-card';
import { GitServerSetup } from '@/features/git/git-server-setup';
import { GitHubAppSection } from '@/features/git/github-app-section';
import { GitHubSetupSteps } from '@/features/git/github-setup-steps';
import { ManifestRedirect } from '@/features/git/manifest-redirect';
import { PROVIDER_CHOICES } from '@/features/git/providers';
import type { ProviderChoice } from '@/features/git/providers';
import { WebhookReachabilityNote } from '@/features/git/webhook-reachability-note';
import {
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
    useDocsUrl,
} from '@/components/settings/settings-card';
import SettingsLayout from '@/features/settings/settings-layout';

type Props = {
    apps: App.Data.Git.GitHubAppData[];
    connections: App.Data.Git.GitConnectionData[];
    canManage: boolean;
    pendingManifest: App.Data.Git.ManifestRedirectData | null;
    webhookUrl: string;
    webhookReachable: boolean;
    setup: string | null;
    oauthCallbackUrl: string;
    gitlabUrl: string;
    canAllowPrivateNetwork: boolean;
};

/**
 * Settings → Git (docs/19 §4, docs/design/flows.md §2): "Where does your
 * code live?" as four provider tiles with one guided flow each, then one
 * card per connection with a single health line.
 */
export default function GitSettings({
    apps,
    connections,
    canManage,
    pendingManifest,
    webhookUrl,
    webhookReachable,
    setup,
    oauthCallbackUrl,
    gitlabUrl,
    canAllowPrivateNetwork,
}: Props) {
    const docsUrl = useDocsUrl();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const connected = apps.length > 0 || connections.length > 0;
    const [choice, setChoice] = useState<ProviderChoice | null>(null);
    const [preset, setPreset] = useState<ConnectPreset | undefined>();
    const pickerRef = useRef<HTMLDivElement>(null);
    const setupConnection =
        connections.find(
            (connection) =>
                connection.id === setup && needsHostKeyCheck(connection),
        ) ?? null;

    const listed = connections.filter(
        (connection) => connection.id !== setupConnection?.id,
    );
    // One primary button on the page: the first card that needs attention.
    const primaryId = listed.find(needsAction)?.id ?? null;
    const firstPlain =
        listed.find(
            (connection) =>
                connection.provider === 'git' &&
                connection.status === 'active' &&
                connection.canManage,
        )?.id ?? null;

    const choose = (next: ProviderChoice) => {
        setPreset(undefined);
        setChoice(next);
    };

    const signInAgain = (connection: App.Data.Git.GitConnectionData) => {
        setPreset({
            baseUrl: connection.url,
            allowPrivateNetwork: connection.allowPrivateNetwork,
            method: connection.authMethod === 'token' ? 'token' : 'oauth',
        });
        setChoice(connection.provider === 'gitlab' ? 'gitlab' : 'gitea');
        requestAnimationFrame(() =>
            pickerRef.current?.scrollIntoView({
                behavior: 'smooth',
                block: 'start',
            }),
        );
    };

    const picker = canManage && pendingManifest === null && (
        <section
            ref={pickerRef}
            aria-labelledby="git-picker"
            className="flex scroll-mt-6 flex-col gap-6 rounded-xl border bg-card p-6 shadow-card"
        >
            <div className="flex max-w-xl flex-col gap-1">
                <h2 id="git-picker" className="type-heading">
                    {connected
                        ? 'Connect another provider'
                        : 'Connect a git provider'}
                </h2>
                <p className="type-body text-muted-foreground">
                    launchroom only reads your code to build it and reports each
                    deploy’s status back to your git host.
                </p>
            </div>
            <ChoiceTiles<ProviderChoice>
                label="Git provider"
                options={PROVIDER_CHOICES}
                value={choice}
                onChange={choose}
                columns={4}
            />
            {choice === 'github' && (
                <div className="flex animate-enter flex-col gap-4">
                    <p className="max-w-prose type-body text-muted-foreground">
                        launchroom deploys through a GitHub App your team owns.
                        GitHub creates it with the permissions launchroom needs
                        and you pick the repositories it can read.
                    </p>
                    {!webhookReachable && (
                        <div className="max-w-xl">
                            <WebhookReachabilityNote webhookUrl={webhookUrl} />
                        </div>
                    )}
                    {apps.length === 0 ? (
                        <GitHubSetupSteps
                            appName={null}
                            installUrl={null}
                            createAction={<CreateGitHubAppForm primary />}
                        />
                    ) : (
                        <CreateGitHubAppForm primary={false} />
                    )}
                </div>
            )}
            {(choice === 'gitlab' || choice === 'gitea') && (
                <ConnectProviderForm
                    key={`${choice}-${preset?.baseUrl ?? ''}`}
                    provider={choice}
                    gitlabUrl={gitlabUrl}
                    oauthCallbackUrl={oauthCallbackUrl}
                    canAllowPrivateNetwork={canAllowPrivateNetwork}
                    preset={preset}
                />
            )}
            {choice === 'git' && (
                <AddGitServerForm
                    canAllowPrivateNetwork={canAllowPrivateNetwork}
                />
            )}
        </section>
    );

    return (
        <>
            <Head title="Git" />

            <InputError message={errors.github ?? errors.git} />

            {pendingManifest !== null && (
                <SettingsCard title="GitHub">
                    <SettingsBody>
                        <GitHubSetupSteps
                            appName={null}
                            installUrl={null}
                            createAction={
                                <ManifestRedirect manifest={pendingManifest} />
                            }
                        />
                    </SettingsBody>
                </SettingsCard>
            )}

            {setupConnection !== null && canManage && (
                <GitServerSetup connection={setupConnection} />
            )}

            {!connected && !canManage && (
                <section className="flex flex-col items-center gap-2 rounded-xl border bg-card px-6 py-10 text-center shadow-card">
                    <h2 className="type-heading">No git provider yet</h2>
                    <p className="max-w-md type-body text-muted-foreground">
                        Ask a team owner or admin to connect GitHub, GitLab,
                        Gitea or your own git server.
                    </p>
                </section>
            )}

            {apps.length === 0 && picker}

            {connected && (
                <section className="flex flex-col gap-3.5">
                    <h2 className="type-heading">Connected</h2>
                    {apps.map((app) => (
                        <GitHubAppSection key={app.id} app={app} />
                    ))}
                    {listed.map((connection) => (
                        <GitConnectionCard
                            key={connection.id}
                            connection={connection}
                            onSignInAgain={signInAgain}
                            primary={connection.id === primaryId}
                            explainWebhook={connection.id === firstPlain}
                        />
                    ))}
                </section>
            )}

            {apps.length > 0 && picker}

            {apps.length > 0 && (
                <SettingsCard
                    title="Advanced"
                    footer={
                        <>
                            Without webhooks, launchroom checks tracked branches
                            every minute.{' '}
                            <LearnMore href={docsUrl('builds/git-providers')}>
                                How pushes arrive
                            </LearnMore>
                        </>
                    }
                >
                    <SettingsRow
                        label="GitHub webhook URL"
                        description="GitHub sends pushes and pull requests here."
                        align="start"
                    >
                        <CopyValue
                            value={webhookUrl}
                            label="webhook URL"
                            className="w-full sm:w-80"
                        />
                    </SettingsRow>
                    {canManage && pendingManifest === null && (
                        <SettingsRow
                            label="Another GitHub App"
                            description="For a second organization or a GitHub Enterprise Server."
                            align="start"
                        >
                            <CreateGitHubAppForm primary={false} />
                        </SettingsRow>
                    )}
                </SettingsCard>
            )}
        </>
    );
}

GitSettings.layout = SettingsLayout;
