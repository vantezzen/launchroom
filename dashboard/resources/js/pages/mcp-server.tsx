import { Head } from '@inertiajs/react';
import { Page, PageHeader } from '@/components/patterns/page';
import { SettingsCard } from '@/components/settings/settings-card';
import { AgentSetup } from '@/features/ai-agents/agent-setup';
import { TokenRow } from '@/features/api-tokens/personal-tokens';
import { mcpServer } from '@/routes';

type Props = {
    mcpUrl: string;
    cliInstall: string;
    team: App.Data.Api.ApiTeamOptionData | null;
    /** The viewer's own tokens that an AI app got by signing in. */
    apps: App.Data.Api.ApiTokenData[];
};

/**
 * MCP (sidebar, docs/16 §7.7): connect an AI app to this launchroom, and the
 * apps already connected.
 */
export default function McpServer({ mcpUrl, cliInstall, team, apps }: Props) {
    return (
        <>
            <Head title="MCP" />
            <Page size="narrow">
                <PageHeader
                    title="MCP"
                    description="Let Claude, Cursor or another AI app deploy, read logs and fix failed deploys."
                />
                {apps.length > 0 && (
                    <SettingsCard
                        title="Connected apps"
                        setting="apps"
                        description="The AI apps you signed in. Each acts as you in one team."
                    >
                        {apps.map((app) => (
                            <TokenRow key={app.id} token={app} />
                        ))}
                    </SettingsCard>
                )}
                <AgentSetup
                    team={team}
                    mcpUrl={mcpUrl}
                    cliInstall={cliInstall}
                />
            </Page>
        </>
    );
}

McpServer.layout = {
    breadcrumbs: [{ title: 'MCP', href: mcpServer() }],
};
