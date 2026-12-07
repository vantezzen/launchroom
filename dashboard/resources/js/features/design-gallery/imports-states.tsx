import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CountSentence } from '@/components/patterns/count-sentence';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { ScopeRows } from '@/components/patterns/scope-rows';
import { TrafficSwitch } from '@/components/patterns/traffic-switch';
import { TransferBar } from '@/components/transfer-bar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/patterns/callout';
import { ChooseStep, chooseLabel } from '@/features/imports/choose-step';
import {
    ConnectForm,
    ConnectedRow,
    missingScopeRows,
} from '@/features/imports/connect-form';
import type { ConnectValues } from '@/features/imports/connect-form';
import {
    CopyLatestList,
    CutoverHints,
    DomainCutoverCard,
} from '@/features/imports/cutover-view';
import { DiscoveryProgress } from '@/features/imports/discovery-progress';
import { DoneSummary } from '@/features/imports/done-view';
import { ImportEntryRow } from '@/features/imports/import-entry';
import { ImportWizard } from '@/features/imports/import-wizard';
import type { ImportStep } from '@/features/imports/import-wizard';
import { NeedsYouList } from '@/features/imports/needs-you';
import {
    consequenceLine,
    ReviewFooter,
    ReviewStep,
} from '@/features/imports/review-step';
import {
    LaunchroomTile,
    ProjectRunCard,
    ResumeRow,
    RunHero,
} from '@/features/imports/run-view';
import type { ItemActions } from '@/features/imports/run-view';
import { SourceLogo, SourcePicker } from '@/features/imports/source-picker';
import {
    at,
    CAPROVER,
    COPY_LATEST,
    COUNTS,
    cutoverDomain,
    DOKPLOY,
    DONE_ISSUES,
    DONE_OK,
    HEROKU,
    OPTIONS,
    PLAN,
    PREVIEWS,
    PROGRESS,
    QUESTIONS,
    RAILWAY,
    COOLIFY,
    RUN,
    runProjects,
    SOURCE_PROJECTS,
    STATS,
    VERCEL,
} from './imports-sample';

/**
 * Imports (D134, docs/notes 2026-12-imports 04): every step of the flow
 * with sample data, plus the shared parts. Sections carry ids for the
 * screenshot script (`#imports-source` … `#imports-parts`).
 */

export const title = 'Imports: from another platform';

const noop = () => {};
const actions: ItemActions = { onRetry: noop, onSkip: noop };

/** A narrow page frame, like `Page size="narrow"`. */
function Frame({
    id,
    label,
    children,
}: {
    id: string;
    label: string;
    children: ReactNode;
}) {
    return (
        <section id={id} className="flex min-w-0 scroll-mt-20 flex-col gap-4">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="mx-auto flex w-full max-w-[768px] min-w-0 flex-col gap-8 rounded-2xl bg-background p-4 ring-1 ring-border sm:p-8">
                {children}
            </div>
        </section>
    );
}

const READ = {
    source: 'Dokploy',
    connect: 'Connected as ana@acme.dev',
    read: '4 projects, 6 apps, 2 databases',
};

function Wizard({
    step,
    summaries,
    footer,
    children,
    source = 'dokploy',
}: {
    step: ImportStep;
    summaries?: Partial<Record<ImportStep, ReactNode>>;
    footer?: ReactNode;
    children: ReactNode;
    source?: App.Enums.Imports.ImportSourceKind | null;
}) {
    return (
        <ImportWizard
            step={step}
            source={source}
            summaries={summaries}
            onStepSelect={noop}
            footer={footer}
        >
            {children}
        </ImportWizard>
    );
}

const emptyValues: ConnectValues = {
    token: '',
    baseUrl: '',
    allowPrivateNetwork: false,
    keep: false,
    scope: '',
    code: '',
};

function ConnectStates() {
    const [values, setValues] = useState<ConnectValues>(emptyValues);
    const [dokploy, setDokploy] = useState<ConnectValues>({
        ...emptyValues,
        baseUrl: 'https://dokploy.acme.dev',
        token: 'dk_live_4f9c',
    });

    return (
        <>
            <Frame
                id="imports-connect"
                label="Connect: Railway, nothing typed yet"
            >
                <Wizard
                    step="connect"
                    source="railway"
                    summaries={{ source: 'Railway' }}
                    footer={
                        <>
                            <Button variant="ghost" className="mr-auto -ml-3">
                                Back
                            </Button>
                            <ReasonHint
                                align="end"
                                reason="Paste the account token first."
                            >
                                <Button disabled>Connect Railway</Button>
                            </ReasonHint>
                        </>
                    }
                >
                    <ConnectForm
                        option={RAILWAY}
                        values={values}
                        onChange={setValues}
                    />
                </Wizard>
            </Frame>
            <Frame
                id="imports-connect-errors"
                label="Connect: Dokploy with a key that lacks a scope"
            >
                <Wizard
                    step="connect"
                    summaries={{ source: 'Dokploy' }}
                    footer={
                        <>
                            <Button variant="ghost" className="mr-auto -ml-3">
                                Back
                            </Button>
                            <Button>Connect Dokploy</Button>
                        </>
                    }
                >
                    <ConnectForm
                        option={DOKPLOY}
                        values={dokploy}
                        onChange={setDokploy}
                        canAllowPrivateNetwork
                        errors={{
                            token: 'Dokploy refused this key. Create a new one under Settings, Profile, API keys.',
                            'scopes.0':
                                'Backups: the key can’t read backup destinations. Create it as an admin.',
                        }}
                    />
                </Wizard>
            </Frame>
            <Frame
                id="imports-connect-hosted"
                label="Connect: Heroku (scope note and CLI command) and Vercel with a team"
            >
                <ConnectForm
                    option={HEROKU}
                    values={emptyValues}
                    onChange={noop}
                />
                <ConnectForm
                    option={VERCEL}
                    values={{ ...emptyValues, scope: 'acme' }}
                    onChange={noop}
                />
            </Frame>
            <Frame
                id="imports-connect-caprover"
                label="Connect: CapRover (a password and an optional two-factor code, only the session is kept)"
            >
                <ConnectForm
                    option={CAPROVER}
                    values={{
                        ...emptyValues,
                        baseUrl: 'https://captain.acme.dev',
                    }}
                    onChange={noop}
                    errors={{
                        token: 'Two-factor authentication is on for this CapRover. Enter the current code from your authenticator app too.',
                    }}
                />
            </Frame>
            <Frame
                id="imports-connect-coolify"
                label="Connect: Coolify (API switch first) and checking the token"
            >
                <ConnectForm
                    option={COOLIFY}
                    values={{
                        ...emptyValues,
                        baseUrl: 'https://coolify.acme.dev',
                    }}
                    onChange={noop}
                    errors={{
                        baseUrl:
                            'Coolify answered “API is disabled.” Turn on API access, then connect again.',
                    }}
                />
                <ConnectForm
                    option={COOLIFY}
                    values={emptyValues}
                    onChange={noop}
                    verifying
                />
            </Frame>
        </>
    );
}

function ChooseStates() {
    const [choices, setChoices] = useState<App.Data.Imports.ImportChoices>({
        everything: false,
        projects: ['shop', 'blog', 'tools'],
        leaveOut: ['worker'],
        importAgain: [],
        names: {},
        answers: [],
    });
    const [everything, setEverything] =
        useState<App.Data.Imports.ImportChoices>({
            ...choices,
            everything: true,
            leaveOut: [],
        });

    return (
        <>
            <Frame id="imports-choose" label="Choose: everything (the default)">
                <Wizard
                    step="choose"
                    summaries={READ}
                    footer={
                        <Button>
                            {chooseLabel(SOURCE_PROJECTS, everything)}
                            <ArrowRight aria-hidden="true" />
                        </Button>
                    }
                >
                    <ChooseStep
                        projects={SOURCE_PROJECTS}
                        counts={COUNTS}
                        questions={QUESTIONS}
                        choices={everything}
                        onChange={setEverything}
                    />
                </Wizard>
            </Frame>
            <Frame
                id="imports-choose-projects"
                label="Choose projects: per item states, a row left out"
            >
                <ChooseStep
                    projects={SOURCE_PROJECTS}
                    counts={COUNTS}
                    questions={QUESTIONS}
                    choices={choices}
                    onChange={setChoices}
                />
            </Frame>
            <Frame
                id="imports-choose-empty"
                label="Choose: an account with nothing to read"
            >
                <ChooseStep
                    projects={[]}
                    counts={{
                        projects: 0,
                        apps: 0,
                        databases: 0,
                        domains: 0,
                        environments: 0,
                    }}
                    questions={[]}
                    choices={everything}
                    onChange={noop}
                />
            </Frame>
        </>
    );
}

function ReviewStates() {
    return (
        <Frame
            id="imports-review"
            label="Review: needs you, grouping line, folded rest, consequence line"
        >
            <Wizard
                step="review"
                summaries={{ ...READ, choose: 'Everything' }}
                footer={
                    <ReviewFooter
                        consequence={consequenceLine(PLAN, STATS, 'dokploy')}
                        onBack={noop}
                        blocked="Answer the 2 questions that hold the start back."
                        action={<Button disabled>Start import</Button>}
                    />
                }
            >
                <ReviewStep
                    plan={PLAN}
                    stats={STATS}
                    previews={PREVIEWS}
                    projects={SOURCE_PROJECTS}
                    source="dokploy"
                    onAnswer={noop}
                />
            </Wizard>
        </Frame>
    );
}

function RunStates() {
    return (
        <>
            <Frame
                id="imports-run"
                label="Run: copying, one answer needed, picked up after a restart"
            >
                <div className="flex flex-col gap-3">
                    <RunHero run={RUN} progress={PROGRESS} />
                    <ResumeRow at={PROGRESS.resumedAt ?? at(4)} />
                </div>
                <NeedsYouList
                    questions={[QUESTIONS[2]]}
                    source="dokploy"
                    onAnswer={noop}
                />
                <div className="flex flex-col gap-4">
                    {runProjects('running').map((project) => (
                        <ProjectRunCard
                            key={project.key}
                            project={project}
                            actions={actions}
                            cutoverHref="#"
                        />
                    ))}
                </div>
            </Frame>
            <Frame
                id="imports-run-partial"
                label="Run: partial failure, the others keep going"
            >
                <RunHero
                    run={{ ...RUN, status: 'running' }}
                    progress={{
                        ...PROGRESS,
                        projectsReady: 1,
                        resumedAt: null,
                        bytesCopied: 13.1 * 1024 ** 3,
                    }}
                />
                {runProjects('partial').map((project) => (
                    <ProjectRunCard
                        key={project.key}
                        project={project}
                        actions={actions}
                        cutoverHref="#"
                    />
                ))}
            </Frame>
        </>
    );
}

function DoneStates() {
    const projects = [
        { name: 'shop', href: '/p/prj_shop' },
        { name: 'internal-tools-2', href: '/p/prj_tools' },
    ];

    return (
        <>
            <Frame
                id="imports-done-issues"
                label="Done with issues: never greener than its worst row"
            >
                <DoneSummary
                    done={DONE_ISSUES}
                    source="dokploy"
                    projects={projects}
                    cutoverHref="#"
                />
            </Frame>
            <Frame
                id="imports-done"
                label="Done: everything runs, connection kept"
            >
                <DoneSummary
                    done={DONE_OK}
                    source="dokploy"
                    projects={projects}
                    cutoverHref="#"
                />
            </Frame>
        </>
    );
}

function CutoverStates() {
    const [checked, setChecked] = useState<Set<string>>(
        new Set(['iri_blog.acme.dev']),
    );
    const toggle = (id: string, on: boolean) =>
        setChecked((current) => {
            const next = new Set(current);

            if (on) {
                next.add(id);
            } else {
                next.delete(id);
            }

            return next;
        });

    return (
        <Frame
            id="imports-cutover"
            label="Switch domains: latest data, then one card per hostname"
        >
            <section className="flex flex-col gap-3.5">
                <h2 className="type-heading">Latest data</h2>
                <CopyLatestList
                    databases={COPY_LATEST}
                    sourceLabel="Dokploy"
                    onCopy={noop}
                />
            </section>
            <section className="flex flex-col gap-3.5">
                <h2 className="type-heading">Latest data, from Heroku</h2>
                <CutoverHints
                    hints={[
                        {
                            text: 'Before Copy latest data, turn on maintenance mode at Heroku and scale the workers to 0, so nothing writes to the old database.',
                            commands: [
                                'heroku maintenance:on --app acme-shop',
                                'heroku ps:scale worker=0 --app acme-shop',
                            ],
                        },
                    ]}
                />
            </section>
            <section className="flex flex-col gap-3.5">
                <h2 className="type-heading">Needs you: Render allow list</h2>
                <NeedsYouList
                    questions={[
                        {
                            ...QUESTIONS[2],
                            id: 'reach_database:render-pg',
                            type: 'reach_database',
                            wait: 'copy',
                            choices: ['check_again', 'upload', 'start_empty'],
                            answer: null,
                            title: 'launchroom can’t reach shop-db yet',
                            detail: 'Render only lets the addresses on its allow list connect.',
                            unlock: 'render_ip_allow_list',
                        },
                    ]}
                    source="render"
                    onAnswer={noop}
                    serverIps={['203.0.113.7']}
                />
            </section>
            {[
                cutoverDomain('at_source', 'shop.acme.dev', true),
                cutoverDomain('switching', 'blog.acme.dev'),
                cutoverDomain('live', 'metabase.acme.dev'),
            ].map((domain) => (
                <DomainCutoverCard
                    key={domain.itemId}
                    domain={domain}
                    source="dokploy"
                    sourceLabel="Dokploy"
                    checked={checked.has(domain.itemId)}
                    onChecked={(on) => toggle(domain.itemId, on)}
                    onCheckNow={noop}
                />
            ))}
        </Frame>
    );
}

function Parts() {
    return (
        <section
            id="imports-parts"
            className="grid min-w-0 scroll-mt-20 gap-8 lg:grid-cols-2"
        >
            <div className="flex min-w-0 flex-col gap-3">
                <p className="type-label text-muted-foreground">
                    CountSentence
                </p>
                <CountSentence
                    lead="Found"
                    parts={[
                        { count: 4, one: 'project' },
                        { count: 9, one: 'app' },
                        { count: 3, one: 'database' },
                        { count: 6, one: 'domain' },
                    ]}
                />
                <CountSentence
                    lead="Found"
                    parts={[
                        { count: 1, one: 'project' },
                        { count: 1, one: 'app' },
                    ]}
                />
            </div>
            <div className="flex min-w-0 flex-col gap-3">
                <p className="type-label text-muted-foreground">
                    ScopeRows: unchecked, granted, missing
                </p>
                <ScopeRows
                    rows={[
                        {
                            id: 'a',
                            label: 'Read projects and apps',
                            detail: 'Permission read',
                            state: 'granted',
                        },
                        {
                            id: 'b',
                            label: 'Read variables and logins',
                            state: 'missing',
                            reason: 'Create the token with read:sensitive, as an owner or admin.',
                        },
                    ]}
                    footnote="launchroom only reads from Coolify. Nothing there is changed."
                />
                <ScopeRows
                    rows={missingScopeRows({
                        'scopes.0': 'read:sensitive: to read variable values',
                    })}
                />
            </div>
            <div className="flex min-w-0 flex-col gap-4">
                <p className="type-label text-muted-foreground">
                    TransferBar: every state
                </p>
                <TransferBar
                    label="postgres-main → shop"
                    copied={0}
                    expected={12 * 1024 ** 3}
                    state="pending"
                />
                <TransferBar
                    label="postgres-main → shop"
                    copied={6.1 * 1024 ** 3}
                    expected={14 * 1024 ** 3}
                    state="running"
                    startedAt={at(16)}
                />
                <TransferBar
                    label="mysql → wordpress"
                    copied={310 * 1024 ** 2}
                    expected={null}
                    state="running"
                    startedAt={at(1)}
                />
                <TransferBar
                    label="postgres-main → ghost"
                    copied={0}
                    expected={2 * 1024 ** 3}
                    state="waiting"
                    detail="Waits until postgres-main is reachable"
                />
                <TransferBar
                    label="postgres-main → ghost"
                    copied={1.2 * 1024 ** 3}
                    expected={2 * 1024 ** 3}
                    state="failed"
                    detail="The source closed the connection."
                />
                <TransferBar
                    label="postgres-main → shop"
                    copied={14 * 1024 ** 3}
                    expected={14 * 1024 ** 3}
                    state="done"
                />
            </div>
            <div className="flex min-w-0 flex-col gap-4">
                <p className="type-label text-muted-foreground">
                    TrafficSwitch: before and after
                </p>
                <TrafficSwitch
                    hostname="app.acme.dev"
                    serving="from"
                    arrowLabel="Switch with DNS"
                    from={{
                        media: <SourceLogo kind="railway" />,
                        name: 'Railway',
                    }}
                    to={{
                        media: <LaunchroomTile />,
                        name: 'launchroom',
                        address: 'web-shop.203-0-113-10.sslip.io',
                        note: 'Ready on its launchroom address',
                    }}
                />
                <TrafficSwitch
                    hostname="app.acme.dev"
                    serving="to"
                    from={{
                        media: <SourceLogo kind="railway" />,
                        name: 'Railway',
                        note: 'Keeps running until you turn it off there',
                    }}
                    to={{
                        media: <LaunchroomTile />,
                        name: 'launchroom',
                        address: 'web-shop.203-0-113-10.sslip.io',
                    }}
                />
                <p className="type-label text-muted-foreground">
                    Entry row (New project, empty projects, Get started)
                </p>
                <ImportEntryRow />
                <p className="type-label text-muted-foreground">
                    Connected row
                </p>
                <ConnectedRow kind="railway" label="Railway" account="acme" />
            </div>
        </section>
    );
}

export default function ImportsStates() {
    const [source, setSource] =
        useState<App.Enums.Imports.ImportSourceKind | null>('railway');

    return (
        <div className="flex flex-col gap-12">
            <Frame
                id="imports-source"
                label="Source: three platforms in two groups, the rest as one line"
            >
                <Wizard
                    step="source"
                    source={null}
                    footer={
                        source && (
                            <Button>
                                Continue with{' '}
                                {
                                    OPTIONS.find(
                                        (option) => option.kind === source,
                                    )?.label
                                }
                            </Button>
                        )
                    }
                >
                    <div className="flex flex-col gap-1">
                        <h2 className="type-heading">
                            Pick where your projects run now
                        </h2>
                        <p className="type-body text-muted-foreground">
                            launchroom copies them into new projects and leaves
                            the old platform as it is.
                        </p>
                    </div>
                    <SourcePicker
                        options={OPTIONS}
                        value={source}
                        onChange={setSource}
                    />
                </Wizard>
            </Frame>

            <ConnectStates />

            <Frame
                id="imports-read"
                label="Read: reading, waiting for a rate limit, stopped"
            >
                <DiscoveryProgress
                    source="railway"
                    phase="variables"
                    done={23}
                    total={41}
                />
                <DiscoveryProgress
                    source="railway"
                    phase="variables"
                    done={23}
                    total={41}
                    resumeAt={at(-18)}
                />
                <Callout
                    tone="error"
                    title="Reading stopped"
                    actions={
                        <Button size="sm" variant="outline">
                            Read again
                        </Button>
                    }
                >
                    Dokploy stopped answering while reading databases. Check
                    that dokploy.acme.dev is up.
                </Callout>
            </Frame>

            <ChooseStates />
            <ReviewStates />
            <RunStates />
            <DoneStates />
            <CutoverStates />
            <Parts />
        </div>
    );
}
