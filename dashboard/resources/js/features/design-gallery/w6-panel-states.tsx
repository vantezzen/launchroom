import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { AlertsChip } from '@/components/attention-chip';
import { StatusPill } from '@/components/status';
import { panelTabs, PanelTabs } from '@/features/service-panel/panel-tabs';
import { secondarySignals } from '@/features/service-panel/panel-signals';
import { ShortGapCard } from '@/features/service-settings/deploy-section';
import { DialogSave } from '@/features/service-settings/section';
import type { SettingsContext } from '@/features/service-settings/settings-context';
import { SourceSection } from '@/features/service-settings/source-section';
import { stagedChangesKey } from '@/features/staged-changes/use-staged-changes';
import type { StagedChanges } from '@/features/staged-changes/use-staged-changes';
import services from '@/routes/projects/services';

/**
 * W6 (D121): the service panel's header and tab row (Variables after Logs,
 * the fade and the open tab scrolled into view on a phone, "5 security
 * updates"), Settings → Source (Branch with Edit, Change repository),
 * the short-gap choice on Deploy and the dialogs' save control. Sample
 * data; buttons post nowhere.
 */

export const title = 'Service panel header, Source and Deploy';

const route: [string, string, string] = [
    'prj_gallery',
    'env_gallery',
    'svc_gallery',
];

function State({
    label,
    width,
    children,
}: {
    label: string;
    width?: number;
    children: ReactNode;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div
                className="@container/settings max-w-full min-w-0 rounded-2xl border bg-background p-5"
                style={width ? { width } : undefined}
            >
                {children}
            </div>
        </div>
    );
}

/** The staged-changes request of the dialogs' save control, answered here. */
function GalleryQueries({ children }: { children: ReactNode }) {
    const [client] = useState(() => {
        const queries = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Infinity } },
        });
        queries.setQueryData(stagedChangesKey(route[1]), {
            count: 0,
            canDeploy: true,
            blockers: [],
            neverDeployed: false,
        } as unknown as StagedChanges);

        return queries;
    });

    return (
        <QueryClientProvider client={client}>{children}</QueryClientProvider>
    );
}

function Header({ tab }: { tab: App.Enums.ServicePanelTab }) {
    const tabs = panelTabs({
        canCommands: true,
        canConsole: true,
        canData: false,
    });

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2.5">
                <h3 className="text-[20px] leading-7 font-semibold">web</h3>
                <StatusPill state="active" label="Live" />
                <AlertsChip
                    alerts={secondarySignals('live', [], {
                        count: 5,
                        href: '#',
                    })}
                />
            </div>
            <div className="border-b">
                <PanelTabs
                    label="web sections"
                    tabs={tabs}
                    current={tab}
                    hrefFor={(id) =>
                        services.show({
                            project: route[0],
                            environment: route[1],
                            service: route[2],
                            tab: id,
                        })
                    }
                    onSelectTab={() => undefined}
                />
            </div>
        </div>
    );
}

const node = {
    id: 'svc_gallery',
    name: 'web',
    slug: 'web',
    kind: 'app',
    subtitle: 'acme/shop',
    logo: 'laravel',
    capabilities: { web: true, listens: true, built: true },
} as unknown as App.Data.Canvas.CanvasNodeData;

function sourceContext(
    source: Partial<App.Data.Canvas.ServiceSourceData>,
): SettingsContext {
    return {
        route,
        node,
        canUpdate: true,
        canDelete: true,
        origin: {
            kind: 'repository',
            label: 'acme/shop',
            href: 'https://github.com/acme/shop',
            branch: 'main',
            host: 'GitHub',
        } as App.Data.Canvas.ServiceOriginData,
        settings: {
            source: {
                type: 'git',
                repository: 'acme/shop',
                rootDirectory: '/',
                branch: 'main',
                branchOverride: null,
                environmentBranch: 'main',
                image: null,
                engine: null,
                version: null,
                versions: [],
                parentName: null,
                provider: 'github',
                ...source,
            },
        } as unknown as App.Data.Canvas.ServiceSettingsData,
    };
}

export default function W6PanelStates() {
    const [gap, setGap] = useState<App.Enums.ShortGapPolicy>('ask');

    return (
        <GalleryQueries>
            <div className="grid gap-8">
                <State label="Panel header: one chip for security updates, Variables after Logs">
                    <Header tab="variables" />
                </State>
                <State
                    label="Phone: the row fades where tabs continue, Settings scrolled into view"
                    width={350}
                >
                    <Header tab="settings" />
                </State>
                <State label="Source: Branch with Edit, Open on GitHub, Change repository">
                    <SourceSection context={sourceContext({})} />
                </State>
                <State label="Source: this service follows another branch, in a monorepo folder">
                    <SourceSection
                        context={sourceContext({
                            branch: 'release',
                            branchOverride: 'release',
                            rootDirectory: '/apps/web',
                        })}
                    />
                </State>
                <State label="Deploy: when memory is short">
                    <ShortGapCard
                        value={gap}
                        disabled={false}
                        onChange={setGap}
                    />
                </State>
                <State label="Dialogs that stage a change: Save and apply or Save for later">
                    <form
                        onSubmit={(event) => event.preventDefault()}
                        className="max-w-lg"
                    >
                        <DialogSave
                            route={route}
                            name="web"
                            stages="restart"
                            onCancel={() => undefined}
                            onSave={() => undefined}
                        />
                    </form>
                </State>
            </div>
        </GalleryQueries>
    );
}
