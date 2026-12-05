import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { Page } from '@/components/patterns/page';
import { SidePanel } from '@/components/patterns/sheet';
import { ImportEntryRow, useCanImport } from '@/features/imports/import-entry';
import { StartEmptyDialog } from '@/features/projects/start-empty-dialog';
import { TemplateSetup } from '@/features/templates/template-setup';
import { create as importCreate } from '@/routes/imports';
import { compose, templates as templatesRoute } from '@/routes/projects';
import { store as templateStore } from '@/routes/projects/templates';
import { RepositoryList } from './repository-list';
import { NoServerNotice, needsServer } from './no-server-notice';
import { RepositoryUrlField } from './repository-url-field';
import {
    BlankCanvasCard,
    ComposeCard,
    DockerImageCard,
    OtherWaysToStart,
    TemplateTile,
} from './start-cards';

type Repository = App.Data.Git.GitRepositoryData;
type Template = App.Data.Templates.TemplateSummaryData;

/** Templates shown on the start screen, in this order when they exist. */
const FEATURED = [
    'umami',
    'nextjs-postgres',
    'n8n',
    'plausible',
    'ghost',
    'supabase',
];

type NewProjectStartProps = {
    providers: string[];
    installUrl: string | null;
    githubConnected: boolean;
    canConnectGit: boolean;
    templates: Template[];
    categories: Record<string, string>;
    onPick: (repository: Repository, branch?: string | null) => void;
    /** Continue with a Docker image ('' opens the image step empty). */
    onImage: (image: string) => void;
    /** Whether the team has a server to deploy to (U06). */
    readiness?: App.Data.Projects.ServerReadinessData | null;
    /** Where a template would go: "Fits on fra-1 (2.1 GB free)" (U27). */
    room?: App.Data.Templates.ServerRoomData | null;
};

/**
 * New project's start screen (docs/08 §13): one field for any public Git
 * URL or Docker image, the team's repositories beside a shelf of
 * templates, then one quiet row with the other ways to start (a Docker
 * image, a blank canvas, a Compose file). Before any Git provider is
 * connected those three are picture cards under the field instead. A team
 * without a server sees "This team has no server yet" above the field.
 */
export function NewProjectStart({
    providers,
    installUrl,
    githubConnected,
    canConnectGit,
    templates,
    categories,
    onPick,
    onImage,
    readiness = null,
    room = null,
}: NewProjectStartProps) {
    const [startEmpty, setStartEmpty] = useState(false);
    const canImport = useCanImport();
    const [open, setOpen] = useState<Template | null>(null);
    const [shown, setShown] = useState<Template | null>(null);
    const openTemplate = (template: Template) => {
        setShown(template);
        setOpen(template);
    };
    // Without a connected provider there's no repository list to lead with:
    // the blank canvas and Compose cards help most then (PRJ-4).
    const firstRun = providers.length === 0;
    const featured = [
        ...FEATURED.flatMap((id) => templates.filter((t) => t.id === id)),
        ...templates.filter((t) => !FEATURED.includes(t.id)),
    ].slice(0, 6);

    return (
        <>
            <Page size="wide" className="gap-12">
                <section
                    aria-labelledby="new-project-title"
                    className="mx-auto flex w-full max-w-[760px] flex-col gap-6 pt-2 sm:pt-6"
                >
                    <h1
                        id="new-project-title"
                        className="text-center type-display sm:text-[36px] sm:leading-[42px]"
                    >
                        Deploy something new
                    </h1>
                    {needsServer(readiness) && readiness && (
                        <NoServerNotice readiness={readiness} />
                    )}
                    <RepositoryUrlField
                        templates={templates}
                        onContinue={(repository, branch) =>
                            onPick(repository, branch)
                        }
                        onUseTemplate={openTemplate}
                        onImage={onImage}
                    />
                    {firstRun && (
                        <div className="grid gap-3 pt-2 sm:grid-cols-3">
                            <DockerImageCard onStart={() => onImage('')} />
                            <BlankCanvasCard
                                onStart={() => setStartEmpty(true)}
                            />
                            <ComposeCard href={compose().url} />
                        </div>
                    )}
                    {firstRun && <ImportEntryRow className="self-center" />}
                </section>

                <div className="grid gap-x-6 gap-y-12 lg:grid-cols-2">
                    <section
                        aria-labelledby="repositories-title"
                        className="flex min-w-0 flex-col gap-3.5"
                    >
                        <div className="flex h-8 items-center">
                            <h2
                                id="repositories-title"
                                className="type-heading"
                            >
                                Your repositories
                            </h2>
                        </div>
                        <RepositoryList
                            providers={providers}
                            installUrl={installUrl}
                            canConnectGit={canConnectGit}
                            githubConnected={githubConnected}
                            onPick={(repository) => onPick(repository)}
                        />
                    </section>

                    <section
                        aria-labelledby="templates-title"
                        className="flex min-w-0 flex-col gap-3.5"
                    >
                        <div className="flex h-8 items-center justify-between gap-4">
                            <h2 id="templates-title" className="type-heading">
                                Start from a template
                            </h2>
                            <Link
                                href={templatesRoute()}
                                className="inline-flex items-center gap-1 type-label text-muted-foreground hover:text-foreground"
                            >
                                All {templates.length} templates
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            </Link>
                        </div>
                        <ul className="grid grid-cols-2 gap-3">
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
                    </section>
                </div>

                {!firstRun && (
                    <OtherWaysToStart
                        composeHref={compose().url}
                        importHref={canImport ? importCreate().url : undefined}
                        onStartEmpty={() => setStartEmpty(true)}
                        onImage={() => onImage('')}
                    />
                )}
            </Page>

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
