import type { ReactNode } from 'react';
import { Callout } from '@/components/patterns/callout';
import { SheetSection } from '@/components/patterns/sheet';
import { NoteList } from '@/features/blueprints/note-list';
import { AddTemplateForm } from '@/features/templates/add-template-sheet';
import { TeamTemplateSection } from '@/features/templates/team-template-section';
import { TemplateGallery } from '@/features/templates/template-gallery';
import { TemplateSetup } from '@/features/templates/template-setup';

export const title = 'Templates: your own templates';

/**
 * A team's own templates (D136) with sample data: the gallery with "Your
 * templates" and with only the quiet add row, the add sheet empty, passing
 * and with problems line by line, a team template's sheet with where it came
 * from, Check for updates with its changes, and a stored file that no longer
 * passes. Buttons post nowhere useful.
 */

type Template = App.Data.Templates.TemplateSummaryData;
type Service = App.Data.Blueprints.BlueprintServicePreviewData;
type Facts = App.Data.Templates.TeamTemplateFactsData;
type Note = App.Data.Blueprints.BlueprintNote;

const ago = (hours: number) =>
    new Date(Date.now() - hours * 3_600_000).toISOString();

function service(
    key: string,
    name: string,
    logo: string,
    memoryMb: number,
    extra: Partial<Service> = {},
): Service {
    return {
        key,
        name,
        kind: 'image',
        logo,
        subtitle: '',
        group: 'internal',
        port: null,
        public: false,
        replicas: 1,
        cpus: 1,
        memoryMb,
        volumes: 0,
        variables: [],
        notes: [],
        choice: null,
        privatePorts: [],
        firewallExceptions: [],
        ...extra,
    };
}

function template(
    id: string,
    name: string,
    logo: string,
    tagline: string,
    services: Service[],
    extra: Partial<Template> = {},
): Template {
    return {
        id,
        name,
        tagline,
        description: tagline,
        category: 'developer',
        logo,
        website: null,
        license: null,
        inputs: [],
        preview: {
            services,
            edges: [],
            cpus: services.reduce((sum, s) => sum + s.cpus * s.replicas, 0),
            memoryMb: services.reduce(
                (sum, s) => sum + s.memoryMb * s.replicas,
                0,
            ),
            volumes: services.reduce((sum, s) => sum + s.volumes, 0),
            sharedVariables: 0,
        },
        needsRepository: false,
        notes: [],
        starter: null,
        signIn: null,
        teamTemplate: null,
        ...extra,
    };
}

const RAW =
    'https://raw.githubusercontent.com/acme/launchroom-templates/main/guestbook.yaml';

function facts(extra: Partial<Facts> = {}): Facts {
    return {
        publicId: 'tpl_01JDEMO0000000000000000000',
        source: 'url',
        sourceUrl: RAW,
        fetchedAt: ago(26),
        updatedAt: ago(26),
        images: [
            {
                service: 'Guestbook',
                image: 'ghcr.io/acme/guestbook:1.4.2@sha256:9f2c1d0b8e7a6f5d4c3b2a1908f7e6d5c4b3a29180f7e6d5c4b3a291807f6e5d',
                pinned: true,
            },
        ],
        problems: [],
        ...extra,
    };
}

const umami = template(
    'umami',
    'Umami',
    'umami',
    'Simple, privacy-friendly website analytics.',
    [
        service('umami', 'Umami', 'umami', 512, {
            public: true,
            group: 'public',
        }),
        service('db', 'Postgres', 'postgres', 512, {
            kind: 'database',
            group: 'data',
            volumes: 1,
        }),
    ],
    { category: 'analytics' },
);
const n8n = template(
    'n8n',
    'n8n',
    'n8n',
    'Workflow automation with a visual editor.',
    [
        service('n8n', 'n8n', 'n8n', 1024, {
            public: true,
            group: 'public',
            volumes: 1,
        }),
    ],
    { category: 'automation' },
);

const guestbookServices = [
    service('web', 'Guestbook', 'app', 512, {
        public: true,
        group: 'public',
        port: 8080,
        subtitle: 'ghcr.io/acme/guestbook',
        variables: [
            {
                key: 'SECRET_KEY',
                secret: true,
                generated: true,
                reference: false,
            },
        ],
    }),
    service('db', 'Postgres', 'postgres', 512, {
        kind: 'database',
        group: 'data',
        volumes: 1,
        subtitle: 'Managed PostgreSQL 17',
    }),
];

const guestbook = template(
    'guestbook',
    'Guestbook',
    'app',
    'Lets visitors leave a note on your site.',
    guestbookServices,
    {
        category: 'content',
        description:
            'A small guestbook with a Postgres database. Built by the Acme web team for event pages.',
        inputs: [
            {
                id: 'domain',
                label: 'Domain',
                type: 'domain',
                optional: true,
                description: null,
                placeholder: null,
            },
        ],
        teamTemplate: facts(),
    },
);

const whoami = template(
    'whoami',
    'Whoami',
    'docker',
    'Answers every request with what it saw.',
    [
        service('whoami', 'Whoami', 'docker', 128, {
            public: true,
            group: 'public',
            port: 8080,
        }),
    ],
    {
        teamTemplate: facts({
            publicId: 'tpl_01JDEMO0000000000000000001',
            source: 'upload',
            sourceUrl: null,
            fetchedAt: null,
            updatedAt: ago(72),
            images: [
                {
                    service: 'Whoami',
                    image: 'docker.io/traefik/whoami:v1.11.0',
                    pinned: false,
                },
            ],
        }),
    },
);

const brokenProblems: Note[] = [
    {
        kind: 'refused',
        message: 'web: privileged is refused: services never get host access.',
        field: 'services.web',
        line: 14,
    },
];

const broken = template(
    'legacy-tool',
    'Legacy tool',
    'app',
    'Open it to see what to fix.',
    [],
    {
        teamTemplate: facts({
            publicId: 'tpl_01JDEMO0000000000000000002',
            source: 'paste',
            sourceUrl: null,
            problems: brokenProblems,
            images: [],
        }),
    },
);

const categories = {
    analytics: 'Analytics',
    automation: 'Automation',
    content: 'Content',
    developer: 'Developer tools',
};

const passing: App.Data.Templates.TemplateCheckData = {
    template: { ...guestbook, teamTemplate: null },
    notes: [
        {
            kind: 'warning',
            message:
                'cache: docker.io/library/memcached:1.6 isn’t pinned by digest. Add @sha256:… so every project gets the same build.',
            field: 'services.cache.image',
            line: 24,
        },
    ],
    images: [
        ...facts().images,
        {
            service: 'Cache',
            image: 'docker.io/library/memcached:1.6',
            pinned: false,
        },
    ],
    slug: 'guestbook',
    replaces: null,
    url: RAW,
    error: null,
};

const failing: App.Data.Templates.TemplateCheckData = {
    template: null,
    notes: [
        {
            kind: 'refused',
            message: 'Unknown key “include”.',
            field: 'include',
            line: 4,
        },
        {
            kind: 'refused',
            message:
                'web: privileged is refused: services never get host access.',
            field: 'services.web',
            line: 15,
        },
        {
            kind: 'refused',
            message:
                'web: the Docker socket is refused: services never get host access.',
            field: 'services.web',
            line: 18,
        },
    ],
    images: [],
    slug: 'guestbook',
    replaces: null,
    url: null,
    error: null,
};

const update: App.Data.Templates.TemplateUpdateData = {
    changed: true,
    changes: [
        {
            kind: 'changed',
            subject: 'Image of web',
            detail: 'ghcr.io/acme/guestbook:1.4.2 → ghcr.io/acme/guestbook:1.5.0',
        },
        { kind: 'added', subject: 'Variable SMTP_HOST of web', detail: null },
        { kind: 'added', subject: 'Service cache', detail: 'managed redis 8' },
    ],
    check: passing,
    sha256: 'a'.repeat(64),
    error: null,
};

function Sheet({
    id,
    label,
    children,
}: {
    id: string;
    label: string;
    children: ReactNode;
}) {
    return (
        <figure id={id} className="flex flex-col gap-2">
            <figcaption className="type-small text-muted-foreground">
                {label}
            </figcaption>
            <div className="flex max-h-[860px] flex-col overflow-y-auto rounded-2xl border bg-card shadow-float [&>section+section]:border-t">
                {children}
            </div>
        </figure>
    );
}

export default function CustomTemplateStates() {
    return (
        <div className="flex flex-col gap-10">
            <div id="custom-templates-gallery">
                <TemplateGallery
                    templates={[umami, n8n, guestbook, whoami, broken]}
                    categories={categories}
                    onOpen={() => {}}
                    onAdd={() => {}}
                />
            </div>
            <div id="custom-templates-gallery-empty">
                <TemplateGallery
                    templates={[umami, n8n]}
                    categories={categories}
                    onOpen={() => {}}
                    onAdd={() => {}}
                />
            </div>
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2 [&>*]:min-w-0">
                <Sheet
                    id="custom-templates-add-empty"
                    label="Add your own template: nothing chosen yet"
                >
                    <AddTemplateForm
                        maxBytes={131072}
                        initial={{ source: 'upload', check: null }}
                    />
                </Sheet>
                <Sheet
                    id="custom-templates-add-url"
                    label="From a URL: passes, with the images it runs"
                >
                    <AddTemplateForm
                        maxBytes={131072}
                        initial={{ source: 'url', text: RAW, check: passing }}
                    />
                </Sheet>
                <Sheet
                    id="custom-templates-add-problems"
                    label="Pasted: problems line by line"
                >
                    <AddTemplateForm
                        maxBytes={131072}
                        initial={{
                            source: 'paste',
                            text: 'schema: launchroom.template/v1\nid: guestbook\nname: Guestbook\ninclude: https://example.com/more.yaml\n…',
                            check: failing,
                        }}
                    />
                </Sheet>
                <Sheet
                    id="custom-templates-sheet"
                    label="A team template: where it came from"
                >
                    <TemplateSetup
                        template={guestbook}
                        url="#"
                        askName
                        submitLabel="Create and deploy"
                        source={
                            <TeamTemplateSection
                                facts={guestbook.teamTemplate!}
                                name="Guestbook"
                                canManage
                            />
                        }
                    />
                </Sheet>
                <Sheet
                    id="custom-templates-update"
                    label="Check for updates: what the new version changes"
                >
                    <TeamTemplateSection
                        facts={guestbook.teamTemplate!}
                        name="Guestbook"
                        canManage
                        initialResult={update}
                    />
                </Sheet>
                <Sheet
                    id="custom-templates-broken"
                    label="A stored file that no longer passes"
                >
                    <TeamTemplateSection
                        facts={broken.teamTemplate!}
                        name="Legacy tool"
                        canManage
                    />
                    <SheetSection>
                        <Callout
                            tone="warning"
                            title="This template doesn’t pass launchroom’s checks"
                        >
                            Add a fixed version with the same id to replace it.
                        </Callout>
                        <NoteList notes={brokenProblems} />
                    </SheetSection>
                </Sheet>
            </div>
        </div>
    );
}
