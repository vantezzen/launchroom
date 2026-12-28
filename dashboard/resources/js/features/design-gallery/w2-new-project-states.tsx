import { useState } from 'react';
import type { ReactNode } from 'react';
import { DetectedPort } from '@/features/new-project/detected-port';
import { NoServerNotice } from '@/features/new-project/no-server-notice';
import { ExampleCard, GitHubCard } from '@/features/new-project/start-cards';
import { EMPTY_DRAFT, draftRows } from '@/features/variables/draft';
import type { VariablesDraft } from '@/features/variables/draft';
import { DraftVariables } from '@/features/variables/draft-variables';

export const title = 'New project: images, settings and no server';

/**
 * New project's states (U04, U06, U09a, U27) with sample data: the
 * first-run cards, "This team has no server yet" for an owner, a Developer
 * and a team with a server waiting, the detected port, and the variables of
 * a service that isn't created yet. Nothing posts anywhere.
 */
function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

const KEYS = [
    'APP_NAME',
    'APP_URL',
    'MAIL_HOST',
    'MAIL_PASSWORD',
    'STRIPE_SECRET_KEY',
    'NEXT_PUBLIC_STRIPE_KEY',
    'SENTRY_DSN',
    'LOG_LEVEL',
];

export default function NewProjectStates() {
    const [draft, setDraft] = useState<VariablesDraft>({
        ...EMPTY_DRAFT,
        values: { APP_NAME: { value: 'Shop', secret: false } },
    });
    const rows = draftRows(draft, {
        found: KEYS,
        required: [{ name: 'STRIPE_SECRET_KEY', reason: null }],
        generated: ['AUTH_SECRET'],
        databases: [
            {
                engine: 'postgres',
                label: 'PostgreSQL',
                keys: ['DATABASE_URL'],
            },
        ],
        addresses: {},
    });
    const [port, setPort] = useState<string | null>(null);

    return (
        <div className="flex flex-col gap-8">
            <Row label="First-run cards">
                <div className="grid gap-4 sm:grid-cols-2">
                    <GitHubCard canConnect onConnect={() => {}} />
                    <ExampleCard
                        url="https://github.com/vantezzen/launchroom-example"
                        state="failed"
                        onUse={() => {}}
                    />
                </div>
            </Row>
            <Row label="No server, team owner">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 0,
                        canAddServer: true,
                    }}
                />
            </Row>
            <Row label="No server, Developer">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 0,
                        canAddServer: false,
                    }}
                />
            </Row>
            <Row label="A server waits for approval">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 1,
                        canAddServer: true,
                    }}
                />
            </Row>
            <Row label="Detected port">
                <div className="max-w-sm rounded-[14px] border bg-card p-5 shadow-card">
                    <DetectedPort
                        id="gallery-port"
                        detected={3000}
                        source="Detected"
                        value={port}
                        onChange={setPort}
                    />
                </div>
            </Row>
            <Row label="Variables of a new service">
                <DraftVariables
                    id="gallery"
                    className="rounded-[14px] border bg-card shadow-card"
                    rows={rows}
                    draft={draft}
                    onChange={setDraft}
                    empty="No variables found"
                />
            </Row>
        </div>
    );
}
