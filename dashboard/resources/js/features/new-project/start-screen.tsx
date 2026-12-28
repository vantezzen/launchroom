import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowRightLeft,
    FileCode2,
    SquareDashed,
} from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { Page } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { SidePanel } from '@/components/patterns/sheet';
import { useCanImport } from '@/features/imports/import-entry';
import { StartEmptyDialog } from '@/features/projects/start-empty-dialog';
import { TemplateSetup } from '@/features/templates/template-setup';
import { create as importCreate } from '@/routes/imports';
import { compose, templates as templatesRoute } from '@/routes/projects';
import { store as templateStore } from '@/routes/projects/templates';
import { ConnectGitHubDialog } from './connect-github-dialog';
import { forgetAddress, keepAddress, keptAddress } from './kept-address';
import {
    ExampleCard,
    GitHubCard,
    SourceCard,
    TemplateTile,
} from './start-cards';
import { StartField } from './start-field';
import { RowIcon } from './switch-row';
import { checkRepository, repositoryOf } from './use-address';

type Repository = App.Data.Git.GitRepositoryData;
type Template = App.Data.Templates.TemplateSummaryData;

/** Templates shown on the start screen, in this order when they exist. */
const FEATURED = ['umami', 'n8n', 'ghost', 'supabase'];

/**
 * New project (docs/08 §13.2): one field for repositories, git URLs, images
 * and templates with the team's repositories under it, then templates and
 * the other sources. Without a connected account two cards follow the field:
 * connect GitHub, or deploy the example.
 */
export function StartScreen({
    providers,
    githubConnected,
    installUrl,
    canConnectGit,
    exampleRepository,
    templates,
    categories,
    room,
    connectOnOpen,
    error,
    onRepository,
    onImage,
}: {
    providers: string[];
    githubConnected: boolean;
    installUrl: string | null;
    canConnectGit: boolean;
    exampleRepository: string | null;
    templates: Template[];
    categories: Record<string, string>;
    room: App.Data.Templates.ServerRoomData | null;
    /** Opened to connect GitHub, from a project that is being set up in another tab. */
    connectOnOpen: boolean;
    /** What went wrong on the way back from GitHub. */
    error?: string;
    onRepository: (repository: Repository, branch: string | null) => void;
    /** Continue with a Docker image ('' opens the page with an empty field). */
    onImage: (image: string) => void;
}) {
    const canImport = useCanImport();
    const [startEmpty, setStartEmpty] = useState(false);
    const [open, setOpen] = useState<Template | null>(null);
    // Stays while the panel slides out.
    const [shown, setShown] = useState<Template | null>(null);
    const [connecting, setConnecting] = useState(
        connectOnOpen && canConnectGit && !githubConnected,
    );
    const [address, setAddress] = useState<string | null>(null);
    // Read once: the address somebody left for GitHub with.
    const [kept] = useState(() =>
        typeof window === 'undefined' ? null : keptAddress(),
    );
    const [example, setExample] = useState<'idle' | 'busy' | 'failed'>('idle');
    // Repositories added by URL (`git`) aren't an account.
    const hasAccount = providers.some((provider) => provider !== 'git');
    const featured = [
        ...FEATURED.flatMap((id) => templates.filter((t) => t.id === id)),
        ...templates.filter((t) => !FEATURED.includes(t.id)),
    ].slice(0, 4);

    const openTemplate = (template: Template) => {
        setShown(template);
        setOpen(template);
    };
    const pick = (repository: Repository, branch: string | null) => {
        forgetAddress();
        onRepository(repository, branch);
    };
    const connect = () => {
        // The app exists: GitHub only has to give it repositories.
        if (installUrl !== null) {
            keepAddress(address);
            window.location.assign(installUrl);
        } else {
            setConnecting(true);
        }
    };
    const deployExample = async () => {
        if (exampleRepository === null) {
            return;
        }

        setExample('busy');

        try {
            const checked = await checkRepository(exampleRepository);

            if (checked.problem !== null) {
                setExample('failed');

                return;
            }

            pick(
                await repositoryOf(checked),
                checked.branch ?? checked.defaultBranch,
            );
        } catch {
            setExample('failed');
        }
    };

    return (
        <>
            <Page size="wide" className="gap-12">
                <section
                    aria-labelledby="new-project-title"
                    className="mx-auto flex w-full max-w-[720px] flex-col gap-6 pt-2 sm:pt-6"
                >
                    <h1
                        id="new-project-title"
                        className="text-center type-display sm:text-[36px] sm:leading-[42px]"
                    >
                        New project
                    </h1>
                    {error && (
                        <p
                            role="alert"
                            className="text-center type-body text-status-error"
                        >
                            {error}
                        </p>
                    )}
                    <StartField
                        connected={providers.length > 0}
                        justConnected={kept !== null && githubConnected}
                        initialValue={kept ?? ''}
                        templates={templates}
                        accessUrl={installUrl}
                        canConnectGit={canConnectGit}
                        onRepository={pick}
                        onTemplate={openTemplate}
                        onImage={onImage}
                        onConnect={connect}
                        onAddressChange={setAddress}
                    />
                    {!hasAccount && (
                        <div className="grid gap-4 sm:auto-cols-fr sm:grid-flow-col">
                            <GitHubCard
                                canConnect={canConnectGit}
                                onConnect={connect}
                            />
                            {exampleRepository !== null && (
                                <ExampleCard
                                    url={exampleRepository}
                                    state={example}
                                    onUse={() => void deployExample()}
                                />
                            )}
                        </div>
                    )}
                </section>

                <Section
                    title="Templates"
                    actions={
                        <Link
                            href={templatesRoute()}
                            className="inline-flex items-center gap-1 rounded-sm type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            All {templates.length}
                            <span className="hidden sm:inline">templates</span>
                            <ArrowRight
                                aria-hidden="true"
                                className="size-3.5"
                            />
                        </Link>
                    }
                >
                    <ul className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        {featured.map((template) => (
                            <li key={template.id}>
                                <TemplateTile
                                    template={template}
                                    category={categories[template.category]}
                                    onOpen={openTemplate}
                                />
                            </li>
                        ))}
                    </ul>
                </Section>

                <Section title="Other sources">
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <SourceCard
                            media={<Logo kind="docker" size={32} decorative />}
                            title="Docker image"
                            line="Public or private"
                            onClick={() => onImage('')}
                        />
                        <SourceCard
                            media={
                                <RowIcon>
                                    <FileCode2 />
                                </RowIcon>
                            }
                            title="Compose file"
                            line="Paste or upload"
                            href={compose()}
                        />
                        {canImport && (
                            <SourceCard
                                media={
                                    <RowIcon>
                                        <ArrowRightLeft />
                                    </RowIcon>
                                }
                                title="Another platform"
                                line="Copy apps and data"
                                href={importCreate()}
                            />
                        )}
                        <SourceCard
                            media={
                                <RowIcon>
                                    <SquareDashed />
                                </RowIcon>
                            }
                            title="Empty project"
                            line="Add services later"
                            onClick={() => setStartEmpty(true)}
                        />
                    </div>
                </Section>
            </Page>

            <ConnectGitHubDialog
                open={connecting}
                onOpenChange={setConnecting}
                onStart={() => keepAddress(address)}
            />
            <StartEmptyDialog open={startEmpty} onOpenChange={setStartEmpty} />
            <SidePanel
                open={open !== null}
                onOpenChange={(next) => !next && setOpen(null)}
                size="lg"
                title={shown?.name ?? ''}
                description={shown?.tagline}
                media={
                    shown ? (
                        <Logo
                            kind={shown.logo}
                            name={shown.name}
                            size={44}
                            decorative
                        />
                    ) : undefined
                }
            >
                {shown && (
                    <TemplateSetup
                        key={shown.id}
                        template={shown}
                        url={templateStore(shown.id).url}
                        askName
                        submitLabel="Create and deploy"
                        room={room}
                    />
                )}
            </SidePanel>
        </>
    );
}
