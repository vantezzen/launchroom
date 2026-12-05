import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { Page, PageHeader } from '@/components/patterns/page';
import { SidePanel } from '@/components/patterns/sheet';
import { TemplateGallery } from '@/features/templates/template-gallery';
import { TemplateSetup } from '@/features/templates/template-setup';
import {
    importMethod,
    index as projectsIndex,
    templates as templatesRoute,
} from '@/routes/projects';
import { store } from '@/routes/projects/templates';

type Template = App.Data.Templates.TemplateSummaryData;

/**
 * "Start from a template" (docs/17 §4): the catalog as an app grid; a
 * template opens a sheet with what you get, what it needs and the few
 * inputs that matter, then deploys directly.
 */
export default function Templates({
    templates,
    categories,
    room,
}: {
    templates: Template[];
    categories: Record<string, string>;
    /** Where it would go (U27); null when no server runs apps. */
    room: App.Data.Templates.ServerRoomData | null;
}) {
    const [open, setOpen] = useState<Template | null>(null);
    const [shown, setShown] = useState<Template | null>(null);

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
                        setShown(template);
                        setOpen(template);
                    }}
                />
            </Page>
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
                        url={store(shown.id).url}
                        askName
                        submitLabel="Create and deploy"
                        room={room}
                    />
                )}
            </SidePanel>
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
