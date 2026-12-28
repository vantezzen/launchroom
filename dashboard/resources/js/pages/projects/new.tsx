import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useEffectEvent, useState } from 'react';
import { toast } from 'sonner';
import { Page } from '@/components/patterns/page';
import { Spinner } from '@/components/ui/spinner';
import { ManifestRedirect } from '@/features/git/manifest-redirect';
import { ImageCheck } from '@/features/new-project/image-check';
import {
    failureMessage,
    useRepositoryById,
} from '@/features/new-project/queries';
import { RepositoryCheck } from '@/features/new-project/repository-check';
import { StartScreen } from '@/features/new-project/start-screen';
import { repositoryName } from '@/features/new-project/start-results';
import { checkRepository } from '@/features/new-project/use-address';

type Repository = App.Data.Git.GitRepositoryData;

type Props = {
    githubConnected: boolean;
    /** Connected providers (`github`, `gitlab`, `gitea`, `git`; docs/19). */
    providers: string[];
    installUrl: string | null;
    /** Set on the way to GitHub: the page posts it there. */
    githubManifest: App.Data.Git.ManifestRedirectData | null;
    exampleRepository: string | null;
    canConnectGit: boolean;
    buildServerOnline: boolean;
    engines: App.Data.Canvas.DatabaseEngineOptionData[];
    serverReadiness: App.Data.Projects.ServerReadinessData;
    room?: App.Data.Templates.ServerRoomData | null;
    templates: App.Data.Templates.TemplateSummaryData[];
    categories: Record<string, string>;
};

/** What the project is made from; kept in the address for reload and Back. */
type Source =
    | { kind: 'repository'; repository: Repository; branch: string }
    | { kind: 'image'; image: string };

function param(name: string): string | null {
    return typeof window === 'undefined'
        ? null
        : new URLSearchParams(window.location.search).get(name);
}

function remember(params: Record<string, string>): void {
    const search = new URLSearchParams(params).toString();

    window.history.replaceState(
        window.history.state,
        '',
        `${window.location.pathname}${search ? `?${search}` : ''}`,
    );
}

/** New project: a source, then Check and deploy (docs/08 §13). */
export default function NewProject({
    githubConnected,
    providers,
    installUrl,
    githubManifest,
    exampleRepository,
    canConnectGit,
    buildServerOnline,
    engines,
    serverReadiness,
    room = null,
    templates,
    categories,
}: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [source, setSource] = useState<Source | null>(() => {
        const image = param('image');

        return image === null ? null : { kind: 'image', image };
    });
    const [connect] = useState(() => param('connect') === 'github');

    const openRepository = (repository: Repository, picked: string | null) => {
        const branch = picked || repository.defaultBranch || 'main';

        setSource({ kind: 'repository', repository, branch });
        remember({ repository: repository.id, branch });
    };
    const back = () => {
        setSource(null);
        remember({});
    };

    const [restoring, setRestoring] = useState(() => param('repository'));
    const restored = useRepositoryById(restoring);

    if (restoring !== null && !restored.isPending) {
        setRestoring(null);

        if (restored.data) {
            setSource({
                kind: 'repository',
                repository: restored.data,
                branch:
                    param('branch') || restored.data.defaultBranch || 'main',
            });
        }
    }

    const restoreError = failureMessage(
        restored.error,
        'The repository list didn’t load.',
    );

    useEffect(() => {
        if (restoreError) {
            remember({});
            toast.error(`Couldn’t reopen the repository. ${restoreError}`);
        }
    }, [restoreError]);

    // GitHub is connected in another tab: the same repository, now through
    // the connection, with everything typed here.
    const publicSource =
        source?.kind === 'repository' && source.repository.provider === 'git'
            ? source
            : null;
    const reconnect = useEffectEvent(async () => {
        if (publicSource === null) {
            return;
        }

        router.reload({ only: ['githubConnected', 'providers', 'installUrl'] });

        try {
            const { repository } = await checkRepository(
                `https://${publicSource.repository.fullName}`,
            );

            if (repository && repository.provider !== 'git') {
                openRepository(repository, publicSource.branch);
                toast.success(
                    `${repositoryName(repository)} is connected through GitHub.`,
                );
            }
        } catch {
            // Still the public repository; the next return to this tab checks again.
        }
    });
    const waits = publicSource !== null && canConnectGit;

    useEffect(() => {
        if (!waits) {
            return;
        }

        let left = false;
        const onChange = () => {
            if (document.visibilityState === 'hidden') {
                left = true;
            } else if (left) {
                left = false;
                void reconnect();
            }
        };

        document.addEventListener('visibilitychange', onChange);

        return () => document.removeEventListener('visibilitychange', onChange);
    }, [waits]);

    if (githubManifest !== null) {
        return (
            <>
                <Head title="New project" />
                <Page size="narrow">
                    <ManifestRedirect manifest={githubManifest} />
                </Page>
            </>
        );
    }

    if (source?.kind === 'image') {
        return (
            <>
                <Head title="New project" />
                <ImageCheck
                    initialImage={source.image}
                    onImageChange={(image) => remember({ image })}
                    onBack={back}
                    engines={engines}
                    readiness={serverReadiness}
                    room={room}
                />
            </>
        );
    }

    if (source !== null) {
        return (
            <>
                <Head title="New project" />
                <RepositoryCheck
                    repository={source.repository}
                    branch={source.branch}
                    onBranchChange={(branch) =>
                        openRepository(source.repository, branch)
                    }
                    onBack={back}
                    engines={engines}
                    buildServerOnline={buildServerOnline}
                    readiness={serverReadiness}
                    room={room}
                    canConnectGit={canConnectGit}
                />
            </>
        );
    }

    if (restoring !== null) {
        return (
            <>
                <Head title="New project" />
                <Page size="wide">
                    <p
                        role="status"
                        className="flex items-center justify-center gap-2.5 py-24 type-body text-muted-foreground"
                    >
                        <Spinner />
                        Opening the repository
                    </p>
                </Page>
            </>
        );
    }

    return (
        <>
            <Head title="New project" />
            <StartScreen
                providers={providers}
                githubConnected={githubConnected}
                installUrl={installUrl}
                canConnectGit={canConnectGit}
                exampleRepository={exampleRepository}
                templates={templates}
                categories={categories}
                room={room}
                connectOnOpen={connect}
                error={errors.github}
                onRepository={openRepository}
                onImage={(image) => {
                    setSource({ kind: 'image', image });
                    remember({ image });
                }}
            />
        </>
    );
}
