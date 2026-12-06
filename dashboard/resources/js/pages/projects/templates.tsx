import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { Callout } from '@/components/patterns/callout';
import { Page, PageHeader } from '@/components/patterns/page';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { NoteList } from '@/features/blueprints/note-list';
import { AddTemplateSheet } from '@/features/templates/add-template-sheet';
import { TeamTemplateSection } from '@/features/templates/team-template-section';
import {
    TemplateGallery,
    templateKey,
} from '@/features/templates/template-gallery';
import { TemplateSetup } from '@/features/templates/template-setup';
import {
    importMethod,
    index as projectsIndex,
    templates as templatesRoute,
} from '@/routes/projects';
import { store as storeTeam } from '@/routes/projects/team-templates';
import { store } from '@/routes/projects/templates';

type Template = App.Data.Templates.TemplateSummaryData;

/**
 * "Start from a template" (docs/17 §4): the catalog as an app grid; a
 * template opens a sheet with what you get, what it needs and the few
 * inputs that matter, then deploys directly. The team's own templates
 * follow launchroom's (D136), and owners and admins add more from here.
 */
export default function Templates({
    templates,
    categories,
    room,
    canManageTemplates,
    maxTemplateBytes,
}: {
    templates: Template[];
    categories: Record<string, string>;
    /** Where it would go (U27); null when no server runs apps. */
    room: App.Data.Templates.ServerRoomData | null;
    canManageTemplates: boolean;
    maxTemplateBytes: number;
}) {
    const [open, setOpen] = useState<string | null>(null);
    const [shownKey, setShownKey] = useState<string | null>(null);
    const [adding, setAdding] = useState(false);
    // Read from the props, so an update or a removal shows at once.
    const shown =
        templates.find((template) => templateKey(template) === shownKey) ??
        null;
    const team = shown?.teamTemplate ?? null;
    const broken = team !== null && team.problems.length > 0;

    return (
        <>
            <Head title="Start from a template" />
            <Page size="wide">
                <PageHeader
                    title="Start from a template"
                    description="Apps and stacks that are ready to run. launchroom generates the secrets and starts the first deploy."
                />
                <TemplateGallery
                    templates={templates}
                    categories={categories}
                    room={room}
                    onOpen={(template) => {
                        setShownKey(templateKey(template));
                        setOpen(templateKey(template));
                    }}
                    onAdd={
                        canManageTemplates ? () => setAdding(true) : undefined
                    }
                />
            </Page>
            <SidePanel
                open={open !== null && shown !== null}
                onOpenChange={(next) => !next && setOpen(null)}
                size="lg"
                title={shown?.name ?? ''}
                description={broken ? undefined : shown?.tagline}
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
                {shown && team && broken && (
                    <>
                        <TeamTemplateSection
                            facts={team}
                            name={shown.name}
                            canManage={canManageTemplates}
                            onRemoved={() => setOpen(null)}
                        />
                        <SheetSection>
                            <Callout
                                tone="warning"
                                title="This template doesn’t pass launchroom’s checks"
                            >
                                Add a fixed version with the same id to replace
                                it.
                            </Callout>
                            <NoteList notes={team.problems} />
                        </SheetSection>
                    </>
                )}
                {shown && !broken && (
                    <TemplateSetup
                        key={templateKey(shown)}
                        template={shown}
                        url={
                            team
                                ? storeTeam(team.publicId).url
                                : store(shown.id).url
                        }
                        askName
                        submitLabel="Create and deploy"
                        room={room}
                        source={
                            team ? (
                                <TeamTemplateSection
                                    facts={team}
                                    name={shown.name}
                                    canManage={canManageTemplates}
                                    onRemoved={() => setOpen(null)}
                                />
                            ) : undefined
                        }
                    />
                )}
            </SidePanel>
            {canManageTemplates && (
                <AddTemplateSheet
                    open={adding}
                    onOpenChange={setAdding}
                    maxBytes={maxTemplateBytes}
                />
            )}
        </>
    );
}

Templates.layout = {
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'New project', href: importMethod() },
        { title: 'Start from a template', href: templatesRoute() },
    ],
};
