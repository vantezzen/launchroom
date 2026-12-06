import type { ReactNode } from 'react';
import { TemplateGallery } from '@/features/templates/template-gallery';
import { TemplateSetup } from '@/features/templates/template-setup';

export const title = 'Templates: room, starter and first sign-in';

/**
 * The template gallery and sheet (U12, U27) with sample data: "Uses up to"
 * cards, the note on a template larger than the biggest server, a stack
 * that opens with its starter chosen, the room line in its three states and
 * the first sign-in callout. Buttons post nowhere useful.
 */

type Template = App.Data.Templates.TemplateSummaryData;
type Service = App.Data.Blueprints.BlueprintServicePreviewData;
type Room = App.Data.Templates.ServerRoomData;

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
    services: Service[],
    extra: Partial<Template> = {},
): Template {
    return {
        id,
        name,
        tagline: `${name} on your own server.`,
        description:
            'See visitors, pages and referrers without cookies or tracking banners.',
        category: 'analytics',
        logo,
        website: null,
        license: 'MIT',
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

const umami = template(
    'umami',
    'Umami',
    'umami',
    [
        service('umami', 'Umami', 'umami', 512, {
            group: 'public',
            public: true,
            port: 3000,
            kind: 'image',
        }),
        service('db', 'Postgres', 'postgres', 512, {
            kind: 'database',
            group: 'data',
            volumes: 1,
        }),
    ],
    {
        website: 'https://umami.is',
        signIn: { user: 'admin', password: 'umami', passwordVariable: null },
    },
);

const laravel = template(
    'laravel-mysql-redis',
    'Laravel',
    'laravel',
    [
        service('app', 'app', 'laravel', 512, {
            kind: 'app',
            group: 'public',
            public: true,
        }),
        service('queue', 'queue', 'worker', 256, { kind: 'worker' }),
        service('scheduler', 'scheduler', 'cron', 256, { kind: 'cron' }),
        service('mysql', 'MySQL', 'mysql', 1024, {
            kind: 'database',
            group: 'data',
            volumes: 1,
        }),
        service('redis', 'Redis', 'redis', 256, {
            kind: 'database',
            group: 'data',
            volumes: 1,
        }),
    ],
    {
        category: 'stacks',
        needsRepository: true,
        starter: 'https://github.com/laravel/laravel',
        license: null,
        description:
            'A Laravel app with MySQL, Redis, a queue worker and the scheduler.',
    },
);

const supabase = template(
    'supabase',
    'Supabase',
    'supabase',
    [
        service('kong', 'Gateway', 'supabase', 1024, { public: true }),
        service('db', 'Postgres', 'postgres', 2048, { kind: 'database' }),
        service('studio', 'Studio', 'supabase', 1024),
        service('auth', 'Auth', 'supabase', 512),
        service('rest', 'REST', 'supabase', 512),
    ],
    { category: 'data' },
);

const room = (freeMb: number, largestMb = 4096): Room => ({
    server: 'fra-1',
    freeMb,
    largestMb,
    replicaMemoryMb: 128,
});

function Sheet({ label, children }: { label: string; children: ReactNode }) {
    return (
        <figure className="flex flex-col gap-2">
            <figcaption className="type-small text-muted-foreground">
                {label}
            </figcaption>
            <div className="flex max-h-[720px] flex-col overflow-y-auto rounded-2xl border bg-card shadow-float [&>section+section]:border-t">
                {children}
            </div>
        </figure>
    );
}

export default function W2TemplateStates() {
    return (
        <div className="flex flex-col gap-8">
            <TemplateGallery
                templates={[umami, laravel, supabase]}
                categories={{
                    analytics: 'Analytics',
                    stacks: 'Stacks',
                    data: 'Data',
                }}
                onOpen={() => {}}
                room={room(2150)}
            />
            <div className="grid gap-6 lg:grid-cols-2">
                <Sheet label="Stack: the starter is chosen on open, fits">
                    <TemplateSetup
                        template={laravel}
                        url="#"
                        askName
                        submitLabel="Create and deploy"
                        room={room(6200, 8192)}
                    />
                </Sheet>
                <Sheet label="One-click app: first sign-in, starts but tight">
                    <TemplateSetup
                        template={umami}
                        url="#"
                        askName
                        submitLabel="Create and deploy"
                        room={room(600)}
                    />
                </Sheet>
                <Sheet label="Not enough free memory">
                    <TemplateSetup
                        template={supabase}
                        url="#"
                        askName
                        submitLabel="Create and deploy"
                        room={room(300)}
                    />
                </Sheet>
            </div>
        </div>
    );
}
