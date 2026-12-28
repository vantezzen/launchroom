import type { ReactNode } from 'react';
import { DatabaseForm } from '@/features/add-service/simple-forms';

/**
 * W12 (D132): Add database with Postgres flavours, plain, with pgvector
 * picked (its own version list) and on a team with only ARM servers, where
 * the official PostGIS image can't run. Sample data; Add database does
 * nothing here.
 */

export const title = 'Add database: Postgres extensions';

const versions = ['18', '17', '16'];

const engines: App.Data.Canvas.DatabaseEngineOptionData[] = [
    {
        engine: 'postgres',
        label: 'PostgreSQL',
        versions,
        defaultVersion: '18',
        tagline: 'Relational, the default',
        provides: ['DATABASE_URL'],
        connectionKeys: { url: ['DATABASE_URL'] },
        category: 'relational',
        flavours: [
            {
                flavour: 'pgvector',
                label: 'pgvector',
                tagline: 'Vector search for AI embeddings',
                versions,
                unavailable: null,
            },
            {
                flavour: 'postgis',
                label: 'PostGIS',
                tagline: 'Maps and location queries',
                versions,
                unavailable: null,
            },
        ],
    },
    {
        engine: 'mysql',
        label: 'MySQL',
        versions: ['8.4'],
        defaultVersion: '8.4',
        tagline: 'Relational',
        provides: ['DATABASE_URL'],
        connectionKeys: { url: ['DATABASE_URL'] },
        category: 'relational',
        flavours: [],
    },
    {
        engine: 'redis',
        label: 'Redis',
        versions: ['7'],
        defaultVersion: '7',
        tagline: 'Cache and queues',
        provides: ['REDIS_URL'],
        connectionKeys: { url: ['REDIS_URL'] },
        category: 'key_value',
        flavours: [],
    },
];

const armOnly: App.Data.Canvas.DatabaseEngineOptionData[] = engines.map(
    (engine) => ({
        ...engine,
        flavours: engine.flavours.map((option) =>
            option.flavour === 'postgis'
                ? {
                      ...option,
                      unavailable:
                          'PostGIS needs an x86 (amd64) server. Your servers that run apps are ARM.',
                  }
                : option,
        ),
    }),
);

const noop = () => {};

function Card({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="max-w-xl rounded-xl border bg-background p-5">
                {children}
            </div>
        </div>
    );
}

export default function W12DatabaseFlavourStates() {
    return (
        <div className="grid gap-8 xl:grid-cols-2">
            <Card label="Postgres, no extensions">
                <DatabaseForm
                    submit={noop}
                    processing={false}
                    errors={{}}
                    engines={engines}
                />
            </Card>
            <Card label="pgvector picked">
                <DatabaseForm
                    submit={noop}
                    processing={false}
                    errors={{}}
                    engines={engines}
                    initialFlavour="pgvector"
                />
            </Card>
            <Card label="Only ARM servers">
                <DatabaseForm
                    submit={noop}
                    processing={false}
                    errors={{}}
                    engines={armOnly}
                />
            </Card>
        </div>
    );
}
