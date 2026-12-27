import { Link, router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useState } from 'react';
import type { ReactNode } from 'react';
import { hasLogo, Logo } from '@/components/logo';
import { FormErrors } from '@/components/patterns/form-errors';
import { OptionCards } from '@/components/patterns/option-cards';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { slugFrom } from '@/lib/slug';
import { cn } from '@/lib/utils';
import { store as imageStore } from '@/routes/projects/import/image';
import { index as registriesIndex } from '@/routes/registry-credentials';
import { DetectedPort } from './detected-port';
import { parseImageReference, shortImageName } from './image-reference';
import type { ImageReference } from './image-reference';
import {
    NoServerNotice,
    needsServer,
    noServerReason,
} from './no-server-notice';
import { failureMessage, useImageInspection } from './queries';

type Inspection = App.Data.Projects.ImageInspectionData;
type Readiness = App.Data.Projects.ServerReadinessData;
type PortChoice = 'web' | 'background';

const CARD =
    'flex flex-col gap-5 rounded-[14px] border bg-card p-5 shadow-card';

/** The image's own mark when we have one (nginx, postgres, ghost…), else Docker's. */
export function imageLogo(reference: ImageReference | null): string {
    const name = reference?.repository.split('/').pop() ?? '';

    return name !== '' && hasLogo(name) ? name : 'docker';
}

/** A short pause before reading the registry for what was typed. */
function useSettled(value: string, ms = 600): string {
    const [settled, setSettled] = useState(value);

    useEffect(() => {
        const timer = window.setTimeout(() => setSettled(value), ms);

        return () => window.clearTimeout(timer);
    }, [value, ms]);

    return settled;
}

function validPort(value: string): number | null {
    const port = Number(value);

    return /^\d{1,5}$/.test(value) && port >= 1 && port <= 65535 ? port : null;
}

/**
 * "Deploy an image" (U04, docs/08 §13): the import step for a Docker image.
 * The image field reads the registry as you type (found, and the ports the
 * image declares), the port is "Detected from the image" with Change, or an
 * explicit choice between a website and a background process when the image
 * declares none, then the project name and Create and deploy. The same
 * shape as the repository import step, so both paths feel like one flow.
 */
export function ImageImport({
    initialImage,
    readiness,
    onBack,
    onImageChange,
}: {
    initialImage: string;
    readiness: Readiness | null;
    onBack: () => void;
    onImageChange: (image: string) => void;
}) {
    const [draft, setDraft] = useState(initialImage);
    const settled = useSettled(draft.trim());
    const parsed = parseImageReference(settled);
    const query = useImageInspection(parsed ? settled : null);
    const inspection = query.data ?? null;
    const typing = draft.trim() !== settled;

    const [serviceName, setServiceName] = useState<string | null>(null);
    const [projectName, setProjectName] = useState<string | null>(null);
    const [portChoice, setPortChoice] = useState<PortChoice | null>(null);
    const [customPort, setCustomPort] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [deploying, setDeploying] = useState(false);

    // Only the settled value goes into the address bar.
    const reportImage = useEffectEvent(onImageChange);

    useEffect(() => {
        reportImage(settled);
    }, [settled]);

    // A new image starts the port choice over.
    const [portFor, setPortFor] = useState(settled);

    if (portFor !== settled) {
        setPortFor(settled);
        setPortChoice(null);
        setCustomPort(null);
    }

    const suggestedName =
        inspection?.name ??
        (parsed ? slugFrom(parsed.repository.split('/').pop() ?? '') : 'app');
    const service = serviceName ?? suggestedName;
    const project = projectName ?? service;
    const detected = inspection?.port ?? null;
    // undefined: not decided yet; null: no address (a background process).
    const port: number | null | undefined =
        detected !== null
            ? customPort !== null
                ? validPort(customPort)
                : detected
            : portChoice === 'background'
              ? null
              : portChoice === 'web'
                ? validPort(customPort ?? '')
                : undefined;
    const typesPort =
        (detected !== null && customPort !== null) ||
        (detected === null && portChoice === 'web');

    const blocked = (): string | null => {
        if (!parsed) {
            return draft.trim() === ''
                ? 'Enter an image name.'
                : 'Enter an image name such as nginx:alpine.';
        }

        if (inspection?.status === 'needs_sign_in') {
            return `Add sign-in details for ${inspection.registry} first.`;
        }

        if (inspection?.status === 'not_found') {
            return 'Fix the image name first.';
        }

        if (typing || query.isPending) {
            return 'Reading the image…';
        }

        if (port === undefined) {
            return 'Choose whether it serves a website.';
        }

        if (port === null && typesPort) {
            return 'Enter a port from 1 to 65535.';
        }

        if (service.trim() === '' || project.trim() === '') {
            return 'Give the project and the service a name.';
        }

        return null;
    };

    const reason = blocked();
    const deployReason =
        reason ??
        (needsServer(readiness) && readiness
            ? noServerReason(readiness)
            : null);

    const submit = (deploy: boolean) => {
        setDeploying(true);
        setErrors({});
        router.post(
            imageStore().url,
            {
                name: project,
                image: settled,
                serviceName: service,
                port: port ?? null,
                deploy,
            },
            {
                onError: (failed) => setErrors(failed),
                onFinish: () => setDeploying(false),
            },
        );
    };

    const title = parsed
        ? `Deploy ${shortImageName(parsed)}`
        : 'Deploy a Docker image';

    return (
        <Page size="narrow">
            <PageHeader
                title={title}
                description={describe(
                    inspection,
                    parsed,
                    typing || query.isFetching,
                )}
                media={
                    <Logo
                        key={imageLogo(parsed)}
                        kind={imageLogo(parsed)}
                        size={44}
                        decorative
                        className="animate-enter"
                    />
                }
                actions={
                    <Button variant="ghost" size="sm" onClick={onBack}>
                        Other ways to start
                    </Button>
                }
            />

            {needsServer(readiness) && readiness && (
                <NoServerNotice readiness={readiness} />
            )}

            <Section title="Image">
                <div className={CARD}>
                    <div className="flex flex-col gap-1.5">
                        <Label htmlFor="image-reference" className="sr-only">
                            Image
                        </Label>
                        <Input
                            id="image-reference"
                            value={draft}
                            autoFocus={initialImage === ''}
                            spellCheck={false}
                            autoCapitalize="off"
                            autoCorrect="off"
                            placeholder="nginx:alpine"
                            aria-invalid={
                                errors.image ||
                                inspection?.status === 'not_found'
                                    ? true
                                    : undefined
                            }
                            aria-describedby="image-reference-status"
                            onChange={(event) => setDraft(event.target.value)}
                            className="h-11 font-mono text-[14px]"
                        />
                        <ImageStatus
                            id="image-reference-status"
                            draft={draft}
                            parsed={parsed}
                            inspection={inspection}
                            pending={
                                typing || (parsed !== null && query.isPending)
                            }
                            error={
                                errors.image ??
                                failureMessage(
                                    query.error,
                                    'Reading the image failed. Try again.',
                                )
                            }
                        />
                    </div>
                </div>
            </Section>

            {parsed && (
                <Section title="Service">
                    <div className={CARD}>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="image-service-name">
                                Service name
                            </Label>
                            <Input
                                id="image-service-name"
                                value={service}
                                maxLength={63}
                                aria-invalid={
                                    errors.serviceName ? true : undefined
                                }
                                onChange={(event) =>
                                    setServiceName(event.target.value)
                                }
                            />
                            {errors.serviceName && (
                                <p className="type-small text-status-error">
                                    {errors.serviceName}
                                </p>
                            )}
                        </div>

                        <PortField
                            inspection={inspection}
                            pending={typing || query.isPending}
                            choice={portChoice}
                            onChoice={(choice) => {
                                setPortChoice(choice);
                                setCustomPort(null);
                            }}
                            custom={customPort}
                            onCustom={setCustomPort}
                            error={errors.port}
                        />
                    </div>
                </Section>
            )}

            {parsed && (
                <Section title="Name and deploy">
                    <div className={CARD}>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="image-project-name">
                                Project name
                            </Label>
                            <Input
                                id="image-project-name"
                                value={project}
                                maxLength={100}
                                aria-invalid={errors.name ? true : undefined}
                                onChange={(event) =>
                                    setProjectName(event.target.value)
                                }
                            />
                            {errors.name && (
                                <p className="type-small text-status-error">
                                    {errors.name}
                                </p>
                            )}
                        </div>
                        <FormErrors
                            errors={errors}
                            shown={[
                                'name',
                                'image',
                                'serviceName',
                                ...(detected !== null || portChoice === 'web'
                                    ? ['port']
                                    : []),
                            ]}
                            title="The project wasn’t created"
                        />
                        <div className="flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <p className="type-small text-muted-foreground">
                                {port
                                    ? `${service || 'It'} gets a free address and runs in production.`
                                    : port === null && !typesPort
                                      ? `${service || 'It'} runs in production without an address.`
                                      : 'One service in production.'}
                            </p>
                            <div className="flex shrink-0 flex-wrap gap-2 sm:justify-end">
                                <Button
                                    variant="outline"
                                    onClick={() => submit(false)}
                                    disabled={deploying || reason !== null}
                                >
                                    Create without deploying
                                </Button>
                                <Button
                                    onClick={() => submit(true)}
                                    disabled={
                                        deploying || deployReason !== null
                                    }
                                >
                                    {deploying && <Spinner />}
                                    Create and deploy
                                </Button>
                            </div>
                        </div>
                        {deployReason && (
                            <p
                                aria-live="polite"
                                className="-mt-2 type-small text-muted-foreground sm:text-right"
                            >
                                {deployReason}
                            </p>
                        )}
                    </div>
                </Section>
            )}
        </Page>
    );
}

function describe(
    inspection: Inspection | null,
    parsed: ImageReference | null,
    busy: boolean,
): string {
    if (!parsed) {
        return 'Any public image on Docker Hub or GitHub, or a private one you added sign-in details for.';
    }

    if (busy && !inspection) {
        return `Reading ${shortImageName(parsed)}…`;
    }

    switch (inspection?.status) {
        case 'found':
            return inspection.private
                ? `A private image on ${inspection.registryLabel}, read with your sign-in details.`
                : `A public image on ${inspection.registryLabel}.`;
        case 'not_found':
            return `launchroom couldn’t find it on ${inspection.registryLabel}.`;
        case 'needs_sign_in':
            return `${inspection.registry} needs sign-in details.`;
        default:
            return 'launchroom copies the image to your servers when it deploys.';
    }
}

/** The line under the image field: reading, found, or what's wrong with the fix. */
function ImageStatus({
    id,
    draft,
    parsed,
    inspection,
    pending,
    error,
}: {
    id: string;
    draft: string;
    parsed: ImageReference | null;
    inspection: Inspection | null;
    pending: boolean;
    error: string | null;
}) {
    let content: ReactNode;

    if (draft.trim() === '') {
        content = (
            <span>
                For example nginx:alpine, ghost:5 or
                ghcr.io/umami-software/umami:postgresql-latest.
            </span>
        );
    } else if (!parsed && !pending) {
        content = (
            <Line state="failed" tone="error">
                That isn’t an image name launchroom can read. Image names are
                lowercase, like nginx:alpine or ghcr.io/owner/app:1.2.
            </Line>
        );
    } else if (error) {
        content = (
            <Line state="failed" tone="error">
                {error}
            </Line>
        );
    } else if (pending || !inspection) {
        content = (
            <>
                <Spinner className="size-3.5" />
                <span>Reading the image…</span>
            </>
        );
    } else if (inspection.status === 'found') {
        const ports = inspection.ports;
        content = (
            <Line state="active">
                {inspection.private ? 'Private' : 'Public'} on{' '}
                {inspection.registryLabel}
                {ports.length > 0
                    ? `, listens on port ${ports.join(', ')}`
                    : ', declares no port'}
            </Line>
        );
    } else if (inspection.status === 'not_found') {
        const gitLike =
            parsed !== null &&
            parsed.registry === 'docker.io' &&
            !parsed.repository.startsWith('library/') &&
            parsed.tag === null;

        content = (
            <Line state="failed" tone="error">
                {inspection.message}
                {gitLike &&
                    ` Looking for a Git repository? Paste its full address, for example github.com/${parsed.repository}.`}
            </Line>
        );
    } else if (inspection.status === 'needs_sign_in') {
        content = (
            <Line state="warning">
                launchroom reads {inspection.registry} only with sign-in
                details.{' '}
                <Link
                    href={registriesIndex()}
                    className="text-foreground underline underline-offset-4"
                >
                    Add them in Private registries
                </Link>
            </Line>
        );
    } else {
        content = <Line state="warning">{inspection.message}</Line>;
    }

    return (
        <p
            id={id}
            aria-live="polite"
            className="flex min-h-5 items-start gap-2 pt-0.5 type-small text-muted-foreground"
        >
            {content}
        </p>
    );
}

function Line({
    state,
    tone,
    children,
}: {
    state: 'active' | 'failed' | 'warning';
    tone?: 'error';
    children: ReactNode;
}) {
    return (
        <>
            <span className="mt-0.5 shrink-0">
                <StatusIcon state={state} />
            </span>
            <span
                className={cn(
                    'min-w-0 break-words',
                    tone === 'error' ? 'text-status-error' : 'text-foreground',
                )}
            >
                {children}
            </span>
        </>
    );
}

/**
 * Detected + Override for the port (design-system §6): the port the image
 * declares with "Detected from the image" and Change; without one, the
 * explicit choice between a website (with its port) and a background
 * process, so an empty field never silently means "no address".
 */
function PortField({
    inspection,
    pending,
    choice,
    onChoice,
    custom,
    onCustom,
    error,
}: {
    inspection: Inspection | null;
    pending: boolean;
    choice: PortChoice | null;
    onChoice: (choice: PortChoice) => void;
    custom: string | null;
    onCustom: (value: string | null) => void;
    error?: string;
}) {
    const detected = inspection?.port ?? null;

    if (pending && !inspection) {
        return (
            <div className="flex flex-col gap-1.5">
                <span className="type-label">Port</span>
                <span className="flex items-center gap-2 type-small text-muted-foreground">
                    <Spinner className="size-3.5" />
                    Looking for the port the image listens on…
                </span>
            </div>
        );
    }

    if (detected !== null) {
        const others = (inspection?.ports ?? []).filter(
            (port) => port !== detected,
        );

        return (
            <DetectedPort
                id="image-port"
                detected={detected}
                source={
                    others.length > 0
                        ? `Detected from the image, which also declares ${others.join(', ')}`
                        : 'Detected from the image'
                }
                value={custom}
                onChange={onCustom}
                error={error}
            />
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-0.5">
                <span className="type-label">Does it serve a website?</span>
                <span className="type-small text-muted-foreground">
                    {inspection?.status === 'found'
                        ? 'The image doesn’t say which port it listens on.'
                        : 'We couldn’t read the port from the image.'}
                </span>
            </div>
            <OptionCards<PortChoice>
                label="Does it serve a website?"
                value={choice}
                onChange={onChoice}
                options={[
                    {
                        value: 'web',
                        title: 'Yes, a website or API',
                        description:
                            'It gets an address. You enter the port it listens on.',
                    },
                    {
                        value: 'background',
                        title: 'No, it runs in the background',
                        description:
                            'No address, for workers, bots and scheduled jobs.',
                    },
                ]}
            />
            {choice === 'web' && (
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor="image-port">Port</Label>
                    <Input
                        id="image-port"
                        inputMode="numeric"
                        autoFocus
                        placeholder="80"
                        value={custom ?? ''}
                        onChange={(event) =>
                            onCustom(event.target.value.replace(/\D/g, ''))
                        }
                        className="w-28 tabular-nums"
                        aria-invalid={error ? true : undefined}
                    />
                    <p className="type-small text-muted-foreground">
                        The image’s documentation usually names it, often 80,
                        8080 or 3000.
                    </p>
                    {error && (
                        <p className="type-small text-status-error">{error}</p>
                    )}
                </div>
            )}
        </div>
    );
}
