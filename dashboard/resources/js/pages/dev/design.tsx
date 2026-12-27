import { Head } from '@inertiajs/react';
import { FolderGit2, GitPullRequest, Rocket } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Logo } from '@/components/logo';
import type { LogoSize } from '@/components/logo';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { EmptyState } from '@/components/patterns/empty-state';
import { LiveWait } from '@/components/patterns/live-wait';
import { OptionCards } from '@/components/patterns/option-cards';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { Stepper } from '@/components/patterns/stepper';
import { TopBarActions } from '@/components/patterns/top-bar';
import { StagedBar, UnsavedBar } from '@/components/patterns/unsaved-bar';
import { Wizard } from '@/components/patterns/wizard';
import { Status, StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Progress } from '@/components/ui/progress';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import ChecksStates from '@/features/design-gallery/checks-states';
import DeployFailureStates from '@/features/design-gallery/deploy-failure-states';
import CommandStates from '@/features/design-gallery/command-states';
import RobotTokenStates from '@/features/design-gallery/robot-token-states';
import AiAgentStates from '@/features/design-gallery/ai-agent-states';
import { DomainVariableStates } from '@/features/design-gallery/domain-variable-states';
import ErrorStates from '@/features/design-gallery/error-states';
import {
    AnalyticsEmptyStates,
    OnboardingProgressStates,
} from '@/features/design-gallery/onboarding-analytics-states';
import SecurityStates from '@/features/design-gallery/security-states';
import ShellStates from '@/features/design-gallery/shell-states';
import StatusStates from '@/features/design-gallery/status-states';
import HibernationStates from '@/features/design-gallery/hibernation-states';
import VisualPrimitives from '@/features/design-gallery/visual-primitives';
import W2AuthStates, {
    title as w2AuthTitle,
} from '@/features/design-gallery/w2-auth-states';
import W2NewProjectStates, {
    title as w2NewProjectTitle,
} from '@/features/design-gallery/w2-new-project-states';
import W2OnboardingStates, {
    title as w2OnboardingTitle,
} from '@/features/design-gallery/w2-onboarding-states';
import W2ProjectsStates, {
    title as w2ProjectsTitle,
} from '@/features/design-gallery/w2-projects-states';
import W2TemplateStates, {
    title as w2TemplateTitle,
} from '@/features/design-gallery/w2-template-states';
import AddServerStates from '@/features/design-gallery/add-server-states';
import ServerTestStates, {
    title as serverTestTitle,
} from '@/features/design-gallery/server-test-states';
import DiskIncidentStates, {
    title as diskIncidentTitle,
} from '@/features/design-gallery/disk-incident-states';
import StorageStates, {
    title as storageTitle,
} from '@/features/design-gallery/storage-states';
import W6PanelStates, {
    title as w6PanelTitle,
} from '@/features/design-gallery/w6-panel-states';
import W6ResourcesStates, {
    title as w6ResourcesTitle,
} from '@/features/design-gallery/w6-resources-states';
import W6TabsStates, {
    title as w6TabsTitle,
} from '@/features/design-gallery/w6-tabs-states';
import W7PromoteStates, {
    title as w7PromoteTitle,
} from '@/features/design-gallery/w7-promote-states';
import W7VariablesStates, {
    title as w7VariablesTitle,
} from '@/features/design-gallery/w7-variables-states';
import W5CanvasStates, {
    title as w5CanvasTitle,
} from '@/features/design-gallery/w5-canvas-states';
import W5PreviewsStates, {
    title as w5PreviewsTitle,
} from '@/features/design-gallery/w5-previews-states';
import W11DomainsStates, {
    title as w11DomainsTitle,
} from '@/features/design-gallery/w11-domains-states';
import W8ServersStates, {
    title as w8ServersTitle,
} from '@/features/design-gallery/w8-servers-states';
import W9SettingsStates, {
    title as w9SettingsTitle,
} from '@/features/design-gallery/w9-settings-states';
import D140SecurityStates, {
    title as d140SecurityTitle,
} from '@/features/design-gallery/d140-security-states';
import W10SecurityStates, {
    title as w10SecurityTitle,
} from '@/features/design-gallery/w10-security-states';
import W10ObserveStates, {
    title as w10ObserveTitle,
} from '@/features/design-gallery/w10-observe-states';
import W10ActivityLogsStates, {
    title as w10ActivityLogsTitle,
} from '@/features/design-gallery/w10-activity-logs-states';
import ImportsStates, {
    title as importsTitle,
} from '@/features/design-gallery/imports-states';
import ImportsP3States, {
    title as importsP3Title,
} from '@/features/design-gallery/imports-p3-states';
import CustomTemplateStates, {
    title as customTemplatesTitle,
} from '@/features/design-gallery/custom-template-states';
import W12CronStates, {
    title as w12CronTitle,
} from '@/features/design-gallery/w12-cron-states';
import RequestCronStates, {
    title as requestCronTitle,
} from '@/features/design-gallery/request-cron-states';
import StStaticStates, {
    title as stStaticTitle,
} from '@/features/design-gallery/st-static-states';
import NdPublicEntryStates, {
    title as ndPublicEntryTitle,
} from '@/features/design-gallery/nd-public-entry-states';
import BsBucketCopyStates, {
    title as bsBucketCopyTitle,
} from '@/features/design-gallery/bs-bucket-copy-states';
import W12DatabaseFlavourStates, {
    title as w12DatabaseFlavourTitle,
} from '@/features/design-gallery/w12-database-flavour-states';
import QcHandledStates, {
    title as qcHandledTitle,
} from '@/features/design-gallery/qc-handled-states';
import PvSitePreviewStates, {
    title as pvSitePreviewTitle,
} from '@/features/design-gallery/pv-site-preview-states';
import LvLiveMomentStates, {
    title as lvLiveMomentTitle,
} from '@/features/design-gallery/lv-live-moment-states';

function Swatch({ name, token }: { name: string; token: string }) {
    return (
        <div className="flex items-center gap-3">
            <span
                className="size-9 shrink-0 rounded-md border"
                style={{ background: `var(${token})` }}
            />
            <span className="flex flex-col">
                <span className="type-label">{name}</span>
                <span className="type-mono-small text-muted-foreground">
                    {token}
                </span>
            </span>
        </div>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid gap-3 border-t py-4 first:border-t-0 sm:grid-cols-[160px_minmax(0,1fr)]">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="flex min-w-0 flex-wrap items-center gap-3">
                {children}
            </div>
        </div>
    );
}

const statuses: { state: StatusState; label: string; detail?: string }[] = [
    { state: 'active', label: 'Live' },
    { state: 'active', label: 'Online' },
    { state: 'progress', label: 'Deploying', detail: 'Building, 41s' },
    { state: 'staged', label: 'Ready to promote' },
    {
        state: 'warning',
        label: 'Last deploy failed',
        detail: 'still serving 3b7d5e1',
    },
    { state: 'failed', label: 'Unreachable', detail: 'for 8 min' },
    { state: 'idle', label: 'Replaced' },
];

const logos = [
    'nextjs',
    'laravel',
    'node',
    'python',
    'postgres',
    'mysql',
    'redis',
    'valkey',
    'mongodb',
    'docker',
    'github',
    'hetzner',
    'cloudflare',
    'worker',
    'cron',
    'unknown-kind',
];

export default function DesignSheet() {
    const [machine, setMachine] = useState<string | null>('minipc');
    const [mode, setMode] = useState<string | null>('builtin');
    const [replicas, setReplicas] = useState(2);
    const [step, setStep] = useState(1);
    const [sheet, setSheet] = useState(false);
    const [dirty, setDirty] = useState(false);
    const [toggle, setToggle] = useState(true);

    return (
        <>
            <Head title="Design primitives" />
            <TopBarActions>
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => setSheet(true)}
                >
                    Open sheet
                </Button>
            </TopBarActions>
            <Page>
                <PageHeader
                    title="Design primitives"
                    description="Every building block in the current theme. Local development only."
                    actions={
                        <>
                            <Button variant="outline">Secondary</Button>
                            <Button>Primary action</Button>
                        </>
                    }
                />

                <Section
                    title="Colour"
                    description="Monochrome chrome; colour for status and data only."
                >
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Swatch name="Frame" token="--frame" />
                        <Swatch name="Background" token="--background" />
                        <Swatch name="Card" token="--card" />
                        <Swatch name="Recessed" token="--recessed" />
                        <Swatch name="Border" token="--border" />
                        <Swatch name="Border strong" token="--border-strong" />
                        <Swatch name="Hover" token="--hover" />
                        <Swatch name="Faint" token="--faint" />
                        <Swatch name="Signal" token="--signal" />
                        <Swatch name="Signal soft" token="--signal-soft" />
                        <Swatch name="OK" token="--status-ok" />
                        <Swatch name="Progress" token="--status-progress" />
                        <Swatch name="Error" token="--status-error" />
                        <Swatch name="Idle" token="--status-idle" />
                    </div>
                    <div className="flex flex-wrap gap-2 pt-2">
                        {[1, 2, 3, 4, 5, 6, 7, 8].map((slot) => (
                            <span
                                key={slot}
                                className="flex items-center gap-1.5 type-small text-muted-foreground"
                            >
                                <span
                                    className="size-3 rounded-sm"
                                    style={{
                                        background: `var(--chart-${slot})`,
                                    }}
                                />
                                chart-{slot}
                            </span>
                        ))}
                    </div>
                </Section>

                <Section title="Type roles">
                    <Card>
                        <CardContent className="flex flex-col gap-3">
                            <p className="type-display">Display 32: heroes</p>
                            <p className="type-title">Title 28: page titles</p>
                            <p className="type-stat">34%: stat 24</p>
                            <p className="type-heading">
                                Heading 16: sections and cards
                            </p>
                            <p className="type-body">
                                Body 14: default UI text, one sentence per
                                description.
                            </p>
                            <p className="type-label">
                                Label 13: forms, tabs, chips
                            </p>
                            <p className="type-small text-muted-foreground">
                                Small 12: meta text and legends
                            </p>
                            <p className="type-mono">
                                mono 13: api.shop.internal:8080
                            </p>
                            <p className="type-mono-small text-muted-foreground">
                                mono-small 12: 3b7d5e1
                            </p>
                        </CardContent>
                    </Card>
                </Section>

                <Section title="Controls">
                    <Card>
                        <CardContent>
                            <Row label="Buttons">
                                <Button>Deploy</Button>
                                <Button variant="outline">Redeploy</Button>
                                <Button variant="ghost">Cancel</Button>
                                <Button variant="secondary">Secondary</Button>
                                <Button variant="destructive">Remove</Button>
                                <Button variant="link">Learn more</Button>
                                <Button size="sm">Small</Button>
                            </Row>
                            <Row label="Chips">
                                <Badge>Runtime</Badge>
                                <Badge variant="outline">Production only</Badge>
                                <Badge variant="ok">Succeeded</Badge>
                                <Badge variant="progress">1 warning</Badge>
                                <Badge variant="destructive">1 error</Badge>
                                <Badge variant="signal">Default</Badge>
                                <Badge variant="staged">New</Badge>
                            </Row>
                            <Row label="Inputs">
                                <div className="grid w-full max-w-sm gap-1.5">
                                    <Label htmlFor="ds-name">Name</Label>
                                    <Input
                                        id="ds-name"
                                        placeholder="e.g. shop"
                                    />
                                </div>
                                <Textarea
                                    className="max-w-sm"
                                    placeholder="Paste a .env file"
                                />
                            </Row>
                            <Row label="Switch, progress">
                                <Switch
                                    checked={toggle}
                                    onCheckedChange={setToggle}
                                    aria-label="Example switch"
                                />
                                <Progress
                                    value={64}
                                    tone="progress"
                                    className="w-40"
                                />
                                <Progress
                                    value={38}
                                    tone="signal"
                                    className="w-40"
                                />
                            </Row>
                            <Row label="Tabs">
                                <Tabs defaultValue="hour">
                                    <TabsList>
                                        <TabsTrigger value="hour">
                                            Hour
                                        </TabsTrigger>
                                        <TabsTrigger value="day">
                                            Day
                                        </TabsTrigger>
                                        <TabsTrigger value="week">
                                            Week
                                        </TabsTrigger>
                                    </TabsList>
                                    <TabsContent
                                        value="hour"
                                        className="type-small text-muted-foreground"
                                    >
                                        Segmented control, same as the project
                                        tabs.
                                    </TabsContent>
                                </Tabs>
                            </Row>
                        </CardContent>
                    </Card>
                </Section>

                <Section
                    title="Status"
                    description="One word per state, always with an icon."
                >
                    <Card>
                        <CardContent>
                            <Row label="Status">
                                {statuses.map((item) => (
                                    <Status key={item.label} {...item} />
                                ))}
                            </Row>
                            <Row label="Status pill">
                                {statuses.map((item) => (
                                    <StatusPill
                                        key={item.label}
                                        state={item.state}
                                        label={item.label}
                                    />
                                ))}
                            </Row>
                        </CardContent>
                    </Card>
                </Section>

                <Section
                    title="Logos"
                    description="Monochrome marks on neutral tiles; unknown kinds get a monogram."
                >
                    <Card>
                        <CardContent>
                            {([20, 32, 44] as LogoSize[]).map((size) => (
                                <Row key={size} label={`${size} px`}>
                                    {logos.map((kind) => (
                                        <Logo
                                            key={kind}
                                            kind={kind}
                                            size={size}
                                            name={
                                                kind === 'unknown-kind'
                                                    ? 'Billing API'
                                                    : undefined
                                            }
                                        />
                                    ))}
                                </Row>
                            ))}
                        </CardContent>
                    </Card>
                </Section>

                <Section title="Cards">
                    <div className="grid gap-4 md:grid-cols-3">
                        <Card>
                            <CardHeader>
                                <CardTitle>Card title</CardTitle>
                                <CardDescription>
                                    One sentence of supporting text.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="type-body text-muted-foreground">
                                Cards hold objects you own. Inside a card, use
                                recessed areas, not nested cards.
                            </CardContent>
                        </Card>
                        <Card className="gap-0 overflow-hidden py-0">
                            <div className="flex h-28 items-center justify-center bg-recessed">
                                <Logo kind="nextjs" size={44} />
                            </div>
                            <div className="flex flex-col gap-1 border-t p-5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="type-heading">web</span>
                                    <Status state="active" label="Live" />
                                </div>
                                <span className="type-small text-muted-foreground">
                                    Media stage, then header
                                </span>
                            </div>
                        </Card>
                        <Card>
                            <CardContent className="flex flex-col gap-1">
                                <span className="type-label text-muted-foreground">
                                    CPU
                                </span>
                                <span className="type-stat">34%</span>
                                <span className="type-small text-muted-foreground">
                                    avg 29% over the last hour
                                </span>
                            </CardContent>
                        </Card>
                    </div>
                </Section>

                <Section title="Empty states">
                    <div className="grid gap-4 md:grid-cols-2">
                        <EmptyState
                            icon={Rocket}
                            action={<Button>Deploy</Button>}
                        >
                            No deployments yet. Push to main or press Deploy.
                        </EmptyState>
                        <EmptyState
                            icon={GitPullRequest}
                            secondary={
                                <Button variant="link">Preview settings</Button>
                            }
                        >
                            Open a pull request to get a preview.
                        </EmptyState>
                    </div>
                </Section>

                <Section
                    title="Choices"
                    description="Choose-your-X tiles and mode cards."
                >
                    <ChoiceTiles
                        label="Machine"
                        value={machine}
                        onChange={setMachine}
                        columns={4}
                        options={[
                            {
                                value: 'cloud',
                                label: 'Cloud server',
                                description: 'Hetzner, DigitalOcean…',
                                media: (
                                    <Logo kind="cloud" size={44} decorative />
                                ),
                            },
                            {
                                value: 'minipc',
                                label: 'Mini PC',
                                description: 'NUC, Mac mini',
                                media: (
                                    <Logo kind="server" size={44} decorative />
                                ),
                            },
                            {
                                value: 'sbc',
                                label: 'Raspberry Pi',
                                description: 'arm64 boards',
                                media: (
                                    <Logo
                                        kind="raspberrypi"
                                        size={44}
                                        decorative
                                    />
                                ),
                            },
                            {
                                value: 'nas',
                                label: 'NAS',
                                description: 'Synology, QNAP',
                                media: <Logo kind="s3" size={44} decorative />,
                                disabled: true,
                                badge: 'Coming soon',
                            },
                        ]}
                        other={{
                            label: 'Something else',
                            description: 'Any Linux machine with Docker',
                            media: <Logo kind="ubuntu" size={32} decorative />,
                            onSelect: () => toast.info('Other selected'),
                        }}
                    />
                    <OptionCards
                        label="Registry"
                        value={mode}
                        onChange={setMode}
                        options={[
                            {
                                value: 'builtin',
                                title: 'Built-in',
                                description:
                                    'Images stay on your servers. Nothing to set up.',
                            },
                            {
                                value: 'own',
                                title: 'Your own registry',
                                description:
                                    'Push to GHCR or any registry you already use.',
                            },
                        ]}
                    />
                </Section>

                <Section title="Guided setup">
                    <div className="grid gap-6 lg:grid-cols-2">
                        <Wizard
                            steps={[
                                {
                                    id: 'what',
                                    title: 'Machine type',
                                    summary: 'Mini PC at home',
                                },
                                {
                                    id: 'does',
                                    title: 'Roles',
                                    summary: 'Runtime and build',
                                },
                                { id: 'connect', title: 'Connect' },
                            ]}
                            current={step}
                            onStepSelect={setStep}
                            footer={
                                <>
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            setStep(Math.max(0, step - 1))
                                        }
                                    >
                                        Back
                                    </Button>
                                    <Button
                                        onClick={() =>
                                            setStep(Math.min(2, step + 1))
                                        }
                                    >
                                        Continue
                                    </Button>
                                </>
                            }
                        >
                            <Stepper
                                label="Replicas"
                                value={replicas}
                                onChange={setReplicas}
                                min={1}
                                max={6}
                                consequence={`fits on ${Math.min(replicas, 3)} servers`}
                                helper="Replicas spread over servers with the runtime role."
                            />
                        </Wizard>
                        <LiveWait
                            media={<Logo kind="server" size={44} decorative />}
                            status="Waiting for studio to connect"
                            hint="Usually under a minute"
                            timeoutSeconds={3}
                            fallback={
                                <Button variant="link">Not working?</Button>
                            }
                        />
                    </div>
                </Section>

                <Section title="Confirm, bars, toasts">
                    <Card>
                        <CardContent>
                            <Row label="Confirm popover">
                                <ConfirmPopover
                                    title="Roll back to 3b7d5e1?"
                                    consequence="web serves the previous version again; the current one stays in history."
                                    confirmLabel="Roll back"
                                    onConfirm={() => {
                                        toast.success('Rolled back');
                                    }}
                                >
                                    <Button variant="outline">Roll back</Button>
                                </ConfirmPopover>
                                <ConfirmPopover
                                    consequence="mara loses access to this team's projects and servers."
                                    confirmLabel="Remove"
                                    tone="destructive"
                                    onConfirm={() => undefined}
                                >
                                    <Button variant="ghost">
                                        Remove member
                                    </Button>
                                </ConfirmPopover>
                            </Row>
                            <Row label="Unsaved bar">
                                <Switch
                                    checked={dirty}
                                    onCheckedChange={setDirty}
                                    aria-label="Show unsaved bar"
                                />
                                <span className="type-small text-muted-foreground">
                                    Floats at the bottom of the page.
                                </span>
                            </Row>
                            <Row label="Toasts">
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        toast.success(
                                            'web is live after 1m 12s',
                                            {
                                                action: {
                                                    label: 'Open',
                                                    onClick: () => undefined,
                                                },
                                            },
                                        )
                                    }
                                >
                                    Success
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        toast.error(
                                            'Build failed: pnpm lockfile is out of date',
                                            {
                                                action: {
                                                    label: 'View',
                                                    onClick: () => undefined,
                                                },
                                            },
                                        )
                                    }
                                >
                                    Error
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        toast('Variable removed', {
                                            action: {
                                                label: 'Undo',
                                                onClick: () => undefined,
                                            },
                                        })
                                    }
                                >
                                    Undo
                                </Button>
                            </Row>
                            <div className="relative mt-2 h-24 rounded-lg bg-recessed">
                                <StagedBar
                                    placement="inline"
                                    count={2}
                                    summary="api will restart"
                                    onDiscard={() => undefined}
                                    onDeploy={() => undefined}
                                />
                            </div>
                        </CardContent>
                    </Card>
                </Section>

                <Section title="Visual primitives">
                    <VisualPrimitives />
                </Section>

                <Section title="Security: things to fix">
                    <SecurityStates />
                </Section>

                <Section title="Service status">
                    <StatusStates />
                </Section>

                <Section title="Hibernation" id="hibernation">
                    <HibernationStates />
                </Section>

                <Section title="Commands">
                    <CommandStates />
                </Section>

                <Section title="Deploys and failures" id="deploys">
                    <DeployFailureStates />
                </Section>
                <Section title="Deploy after checks pass">
                    <ChecksStates />
                </Section>

                <Section title="Robot tokens">
                    <RobotTokenStates />
                </Section>

                <Section title="AI agents" id="ai-agents">
                    <AiAgentStates />
                </Section>

                <Section title="Get started progress">
                    <OnboardingProgressStates />
                </Section>

                <Section title={w2OnboardingTitle} id="w2-get-started">
                    <W2OnboardingStates />
                </Section>

                <Section title={w2NewProjectTitle} id="w2-new-project">
                    <W2NewProjectStates />
                </Section>

                <Section title={w2TemplateTitle} id="w2-templates">
                    <W2TemplateStates />
                </Section>

                <Section title={customTemplatesTitle} id="custom-templates">
                    <CustomTemplateStates />
                </Section>

                <Section title={w2ProjectsTitle} id="w2-projects">
                    <W2ProjectsStates />
                </Section>

                <Section title={w2AuthTitle} id="w2-auth">
                    <W2AuthStates />
                </Section>

                <Section title={w6PanelTitle} id="w6-panel">
                    <W6PanelStates />
                </Section>

                <Section title={w6TabsTitle} id="w6-tabs">
                    <W6TabsStates />
                </Section>

                <Section title={w6ResourcesTitle} id="w6-resources">
                    <W6ResourcesStates />
                </Section>

                <Section title={importsTitle} id="imports">
                    <ImportsStates />
                </Section>

                <Section title={importsP3Title} id="imports-p3">
                    <ImportsP3States />
                </Section>

                <Section title={w12CronTitle} id="w12-cron">
                    <W12CronStates />
                </Section>

                <Section title={requestCronTitle} id="request-cron">
                    <RequestCronStates />
                </Section>

                <Section title={stStaticTitle} id="st-static">
                    <StStaticStates />
                </Section>

                <Section title={ndPublicEntryTitle} id="nd-public-entry">
                    <NdPublicEntryStates />
                </Section>

                <Section title={bsBucketCopyTitle} id="bs-bucket-copy">
                    <BsBucketCopyStates />
                </Section>

                <Section
                    title={w12DatabaseFlavourTitle}
                    id="w12-database-flavours"
                >
                    <W12DatabaseFlavourStates />
                </Section>

                <Section title={w7PromoteTitle} id="w7-promote">
                    <W7PromoteStates />
                </Section>

                <Section title={w7VariablesTitle} id="w7-variables">
                    <W7VariablesStates />
                </Section>

                <Section title={w5CanvasTitle} id="w5-canvas">
                    <W5CanvasStates />
                </Section>

                <Section title={w5PreviewsTitle} id="w5-previews">
                    <W5PreviewsStates />
                </Section>

                <Section title={w8ServersTitle} id="w8-servers">
                    <W8ServersStates />
                </Section>

                <Section title={w9SettingsTitle} id="w9-settings">
                    <W9SettingsStates />
                </Section>

                <Section title={w11DomainsTitle} id="w11-domains">
                    <W11DomainsStates />
                </Section>

                <Section title={w10SecurityTitle} id="w10-security">
                    <W10SecurityStates />
                </Section>

                <Section title={d140SecurityTitle} id="d140-security">
                    <D140SecurityStates />
                </Section>

                <Section title={w10ObserveTitle} id="w10-observe">
                    <W10ObserveStates />
                </Section>

                <Section title={w10ActivityLogsTitle} id="w10-activity">
                    <W10ActivityLogsStates />
                </Section>

                <Section title="Analytics empty states">
                    <AnalyticsEmptyStates />
                </Section>

                <Section title="Error pages">
                    <ErrorStates />
                </Section>

                <Section title="Domains and variables: live checks and fixes">
                    <DomainVariableStates />
                </Section>

                <Section title="Attention, reasons and docs links" id="shell">
                    <ShellStates />
                </Section>

                <Section title="Add a server" id="add-server">
                    <AddServerStates />
                </Section>

                <Section title={serverTestTitle} id="server-test">
                    <ServerTestStates />
                </Section>

                <Section title={diskIncidentTitle} id="disk-incident">
                    <DiskIncidentStates />
                </Section>

                <Section title={storageTitle} id="storage">
                    <StorageStates />
                </Section>

                <Section title={qcHandledTitle} id="handled">
                    <QcHandledStates />
                </Section>

                <Section title={pvSitePreviewTitle} id="site-previews">
                    <PvSitePreviewStates />
                </Section>

                <Section title={lvLiveMomentTitle} id="live-moment">
                    <LvLiveMomentStates />
                </Section>
            </Page>

            <UnsavedBar
                open={dirty}
                onReset={() => setDirty(false)}
                onSave={() => setDirty(false)}
            />

            <SidePanel
                open={sheet}
                onOpenChange={setSheet}
                size="md"
                media={<Logo kind="nextjs" size={32} decorative />}
                title="web"
                status={<StatusPill state="active" label="Live" />}
                description="Next.js 16 from acme/shop"
            >
                <SheetSection
                    title="Public networking"
                    description="Reachable from the internet."
                    control={
                        <Switch defaultChecked aria-label="Public networking" />
                    }
                >
                    <p className="type-mono text-muted-foreground">
                        shop.acme.com
                    </p>
                </SheetSection>
                <SheetSection
                    title="Source"
                    description="Deploys on every push to main."
                >
                    <div className="flex items-center gap-2 type-body">
                        <FolderGit2
                            aria-hidden="true"
                            className="size-4 text-muted-foreground"
                        />
                        acme/shop
                    </div>
                </SheetSection>
                <SheetSection title="Danger zone">
                    <div>
                        <Button variant="destructive" size="sm">
                            Remove service
                        </Button>
                    </div>
                </SheetSection>
                <UnsavedBar
                    placement="inline"
                    open
                    onReset={() => undefined}
                    onSave={() => undefined}
                />
            </SidePanel>
        </>
    );
}

DesignSheet.layout = {
    breadcrumbs: [{ title: 'Design primitives', href: '/dev/design' }],
};
