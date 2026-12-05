import { useState } from 'react';
import type { ReactNode } from 'react';
import { DetectedPort } from '@/features/new-project/detected-port';
import { EnvExampleInputs } from '@/features/new-project/env-example-inputs';
import type { EnvValue } from '@/features/new-project/env-example-inputs';
import { NoServerNotice } from '@/features/new-project/no-server-notice';
import {
    BlankCanvasCard,
    ComposeCard,
    DockerImageCard,
} from '@/features/new-project/start-cards';

export const title = 'New project: images, settings and no server';

/**
 * New project's states (U04, U06, U09a, U27) with sample data: the three
 * first-run start cards, "This team has no server yet" for an owner, a
 * Developer and a team with a server waiting, the detected port, and the
 * `.env.example` inputs. Nothing posts anywhere.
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
    const [values, setValues] = useState<Record<string, EnvValue>>({
        APP_NAME: { value: 'Shop', secret: false },
    });
    const [port, setPort] = useState<string | null>(null);

    return (
        <div className="flex flex-col gap-8">
            <Row label="First-run start cards">
                <div className="grid gap-3 sm:grid-cols-3">
                    <DockerImageCard onStart={() => {}} />
                    <BlankCanvasCard onStart={() => {}} />
                    <ComposeCard href="#" />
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
            <Row label=".env.example on the import step">
                <div className="rounded-[14px] border bg-card p-5 shadow-card">
                    <EnvExampleInputs
                        id="gallery"
                        path=".env.example"
                        keys={KEYS}
                        values={values}
                        onChange={setValues}
                    />
                </div>
            </Row>
        </div>
    );
}
