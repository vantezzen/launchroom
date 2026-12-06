import { router } from '@inertiajs/react';
import {
    ArrowUpRight,
    ChevronRight,
    DatabaseZap,
    Info,
    KeyRound,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { logoLabel } from '@/components/logo';
import { Callout } from '@/components/patterns/callout';
import { MetaLine } from '@/components/patterns/meta-line';
import { SheetSection } from '@/components/patterns/sheet';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { BlueprintCanvas } from '@/features/blueprints/blueprint-canvas';
import { plural } from '@/lib/format';
import { requestJson, RequestFailed } from '@/lib/http';
import { addUrl } from '@/routes/projects/import';
import { fitWords, memoryWords, templateFit } from './fit';
import { RepositoryField } from './repository-field';
import type { RepositoryChoice } from './repository-field';
import { TemplateImages } from './team-template-section';
import { TemplateFirewall } from './template-firewall';

type Template = App.Data.Templates.TemplateSummaryData;
type Room = App.Data.Templates.ServerRoomData;
type Repository = App.Data.Git.GitRepositoryData;

function cpuLabel(cpus: number): string {
    return String(Number(cpus.toFixed(2)));
}

/**
 * Why the primary action is disabled, said beside it (U12): a disabled
 * button takes no pointer events, so a tooltip can't carry it.
 */
export function blockedReason({
    askName,
    name,
    needsRepository,
    hasSource,
}: {
    askName: boolean;
    name: string;
    needsRepository: boolean;
    hasSource: boolean;
}): string | null {
    if (askName && name.trim() === '') {
        return 'Name the project first.';
    }

    return needsRepository && !hasSource ? 'Pick a repository first.' : null;
}

/**
 * A template's detail and guided setup (docs/17 §4): what you get (the
 * canvas it creates), what it needs, and only the few inputs that matter.
 * Used in the gallery's sheet and in the canvas' add sheet.
 */
export function TemplateSetup({
    template,
    url,
    askName,
    submitLabel,
    onDone,
    room,
    source: sourceSection,
}: {
    template: Template;
    url: string;
    /** New projects are named; catalog additions go into the open project. */
    askName: boolean;
    submitLabel: string;
    onDone?: () => void;
    /** Where it would go: "Fits on fra-1 (2.1 GB free)" (U27). */
    room?: Room | null;
    /** A team's own template (D136): where it came from, under the description. */
    source?: ReactNode;
}) {
    const [name, setName] = useState(template.name);
    const [inputs, setInputs] = useState<Record<string, string>>(() =>
        Object.fromEntries(
            template.inputs
                .filter((input) => input.type !== 'repository')
                .map((input) => [
                    input.id,
                    input.type === 'text' ? (input.placeholder ?? '') : '',
                ]),
        ),
    );
    const [repository, setRepository] = useState<RepositoryChoice | null>(null);
    // A stack with a public starter starts from it, so it deploys as it opens (U12).
    const [useStarter, setUseStarter] = useState(
        template.needsRepository && template.starter !== null,
    );
    const starter = template.starter
        ? {
              url: template.starter,
              framework: logoLabel(template.logo),
              logo: template.logo,
          }
        : null;
    const hasSource = useStarter || repository !== null;
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const generated = template.preview.services.flatMap((service) =>
        service.variables
            .filter((variable) => variable.generated && variable.secret)
            .map((variable) => variable.key),
    );
    // Moving from another server: its data goes in before the first deploy (docs/14 §12.9).
    const database = template.preview.services.find(
        (service) => service.kind === 'database',
    );
    const fields = template.inputs.filter(
        (input) => input.type !== 'repository',
    );
    const general = Object.entries(errors).find(
        ([key]) => !['name', 'repository', 'branch'].includes(key),
    )?.[1];

    const blocked = blockedReason({
        askName,
        name,
        needsRepository: template.needsRepository,
        hasSource,
    });
    const fit = fitWords(templateFit(template.preview, room));
    const services = template.preview.services;
    const source = template.website
        ? null
        : useStarter && starter
          ? `Built from the ${starter.framework} starter`
          : repository
            ? `Built from ${repository.repository.fullName}`
            : null;

    const post = (deployNow: boolean, choice: RepositoryChoice | null) => {
        router.post(
            url,
            {
                ...(askName ? { name } : {}),
                inputs,
                deploy: deployNow,
                repository: choice?.repository.id ?? null,
                branch: choice?.branch ?? null,
            },
            {
                onSuccess: () => onDone?.(),
                onError: (failed) => setErrors(failed),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const submit = (deployNow: boolean) => {
        setProcessing(true);
        setErrors({});

        if (!(useStarter && starter)) {
            post(deployNow, repository);

            return;
        }

        // The starter is added like a pasted URL only when it is used.
        requestJson<Repository>('post', addUrl().url, { url: starter.url })
            .then((added) =>
                post(deployNow, {
                    repository: added,
                    branch: added.defaultBranch ?? 'main',
                }),
            )
            .catch((failure: unknown) => {
                setProcessing(false);
                setErrors({
                    repository:
                        failure instanceof RequestFailed
                            ? failure.message
                            : 'The starter couldn’t be added. Try again.',
                });
            });
    };

    return (
        <>
            <SheetSection>
                <p className="type-body text-muted-foreground">
                    {template.description}
                </p>
            </SheetSection>

            {sourceSection}

            <SheetSection title="What you get">
                <BlueprintCanvas
                    preview={template.preview}
                    pending={
                        template.needsRepository && !hasSource
                            ? {
                                  keys: template.preview.services
                                      .filter(
                                          (service) => service.kind === 'app',
                                      )
                                      .map((service) => service.key),
                                  label: 'Needs a repository',
                              }
                            : undefined
                    }
                />
                {template.teamTemplate && (
                    <TemplateImages images={template.teamTemplate.images} />
                )}
                {generated.length > 0 && (
                    <p className="flex items-start gap-2 type-small text-muted-foreground">
                        <KeyRound
                            aria-hidden="true"
                            className="mt-0.5 size-3.5 shrink-0"
                        />
                        <span>
                            {generated.join(', ')}{' '}
                            {generated.length === 1 ? 'is' : 'are'} generated
                            for you and stored as{' '}
                            {generated.length === 1 ? 'a secret' : 'secrets'}.
                        </span>
                    </p>
                )}
            </SheetSection>

            {template.preview.services.some(
                (service) => service.firewallExceptions.length > 0,
            ) && (
                <SheetSection title="Web firewall">
                    <TemplateFirewall
                        services={template.preview.services}
                        team={template.teamTemplate !== null}
                    />
                </SheetSection>
            )}

            {template.notes.length > 0 && (
                <SheetSection title="Good to know">
                    <ul className="flex flex-col gap-2">
                        {template.notes.map((note) => (
                            <li
                                key={note}
                                className="flex items-start gap-2 type-small text-muted-foreground"
                            >
                                <Info
                                    aria-hidden="true"
                                    className="mt-0.5 size-3.5 shrink-0"
                                />
                                <span>{note}</span>
                            </li>
                        ))}
                    </ul>
                </SheetSection>
            )}

            {template.signIn && <SignInCallout signIn={template.signIn} />}

            <SheetSection title="Resources">
                <dl className="grid grid-cols-3 overflow-hidden rounded-xl border bg-recessed">
                    {[
                        ['CPU', cpuLabel(template.preview.cpus)],
                        ['Memory', memoryWords(template.preview.memoryMb)],
                        ['Volumes', String(template.preview.volumes)],
                    ].map(([label, value], index) => (
                        <div
                            key={label}
                            className={
                                'flex flex-col gap-0.5 px-4 py-3' +
                                (index > 0 ? ' border-l' : '')
                            }
                        >
                            <dt className="type-small text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="type-heading tabular-nums">
                                {value}
                            </dd>
                        </div>
                    ))}
                </dl>
                <p className="type-small text-muted-foreground">
                    {services.length > 1
                        ? `The most all ${services.length} services together can use. They rarely reach it, and you can change it after it deploys.`
                        : 'The most it can use. Services rarely reach it, and you can change it after it deploys.'}
                </p>
                {services.length > 1 && (
                    <details className="group">
                        <summary className="flex w-fit cursor-pointer list-none items-center gap-1 rounded-sm type-small text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                            <ChevronRight
                                aria-hidden="true"
                                className="size-3.5 transition-transform duration-fast group-open:rotate-90"
                            />
                            Per service
                        </summary>
                        <ul className="mt-2 divide-y rounded-xl border">
                            {services.map((service) => (
                                <li
                                    key={service.key}
                                    className="flex items-baseline justify-between gap-4 px-3 py-2 type-small"
                                >
                                    <span className="min-w-0 truncate">
                                        {service.name}
                                        {service.replicas > 1 && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                (
                                                {plural(
                                                    service.replicas,
                                                    'replica',
                                                )}
                                                )
                                            </span>
                                        )}
                                    </span>
                                    <span className="shrink-0 text-muted-foreground tabular-nums">
                                        {plural(
                                            Number(cpuLabel(service.cpus)),
                                            'CPU',
                                        )}
                                        , {memoryWords(service.memoryMb)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
                {fit &&
                    (fit.tone === 'warning' ? (
                        <Callout tone="warning" title={fit.title}>
                            {fit.line}
                        </Callout>
                    ) : (
                        <div className="flex items-start gap-2 type-small">
                            <span className="mt-0.5 shrink-0">
                                <StatusIcon state="active" />
                            </span>
                            <span className="flex flex-col gap-0.5">
                                <span className="text-foreground">
                                    {fit.title}
                                </span>
                                {fit.line && (
                                    <span className="text-muted-foreground">
                                        {fit.line}
                                    </span>
                                )}
                            </span>
                        </div>
                    ))}
            </SheetSection>

            <SheetSection title="Set it up">
                <div className="flex flex-col gap-4">
                    {askName && (
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="template-name">Project name</Label>
                            <Input
                                id="template-name"
                                value={name}
                                maxLength={100}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                                aria-invalid={errors.name ? true : undefined}
                            />
                            {errors.name && (
                                <p className="type-small text-status-error">
                                    {errors.name}
                                </p>
                            )}
                        </div>
                    )}
                    {template.needsRepository && (
                        <div className="flex flex-col gap-1.5">
                            <Label>Repository</Label>
                            <RepositoryField
                                value={repository}
                                onChange={setRepository}
                                error={errors.repository ?? errors.branch}
                                starter={starter}
                                useStarter={useStarter}
                                onUseStarter={setUseStarter}
                            />
                        </div>
                    )}
                    {fields.map((input) => (
                        <div key={input.id} className="flex flex-col gap-1.5">
                            <Label htmlFor={`input-${input.id}`}>
                                {input.label}
                                {input.optional && (
                                    <span className="font-normal text-muted-foreground">
                                        {' '}
                                        (optional)
                                    </span>
                                )}
                            </Label>
                            <Input
                                id={`input-${input.id}`}
                                type={input.type === 'email' ? 'email' : 'text'}
                                className={
                                    input.type === 'domain'
                                        ? 'font-mono'
                                        : undefined
                                }
                                placeholder={
                                    input.type === 'domain'
                                        ? 'app.example.com'
                                        : (input.placeholder ?? undefined)
                                }
                                value={inputs[input.id] ?? ''}
                                onChange={(event) =>
                                    setInputs((current) => ({
                                        ...current,
                                        [input.id]: event.target.value,
                                    }))
                                }
                            />
                            {input.description && (
                                <p className="type-small text-muted-foreground">
                                    {input.description}
                                </p>
                            )}
                        </div>
                    ))}
                    {general && (
                        <p className="type-body text-status-error">{general}</p>
                    )}
                </div>
            </SheetSection>

            {askName && database && (
                <SheetSection>
                    <p className="flex items-start gap-2 type-small text-muted-foreground">
                        <DatabaseZap
                            aria-hidden="true"
                            className="mt-0.5 size-3.5 shrink-0"
                        />
                        <span>
                            Moving existing data? Choose{' '}
                            <span className="text-foreground">
                                Create without deploying
                            </span>
                            , open {database.name} and choose{' '}
                            <span className="text-foreground">
                                Import data before the first deploy
                            </span>{' '}
                            in its Backups settings. The first deploy then
                            starts with your data.
                        </span>
                    </p>
                </SheetSection>
            )}

            {/* The actions stay in view on a long sheet (-bottom-16 cancels the scroll area's bottom padding). */}
            <SheetSection className="sticky -bottom-16 z-10 border-t bg-card">
                <div className="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <MetaLine className="min-w-0 type-small text-muted-foreground">
                        {template.license}
                        {template.website ? (
                            <a
                                href={template.website}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-0.5 underline-offset-2 hover:text-foreground hover:underline"
                            >
                                {new URL(template.website).hostname}
                                <ArrowUpRight
                                    aria-hidden="true"
                                    className="size-3"
                                />
                            </a>
                        ) : (
                            source && <span className="truncate">{source}</span>
                        )}
                    </MetaLine>
                    <div className="flex shrink-0 flex-col gap-2 sm:items-end">
                        <div className="flex flex-wrap gap-2 sm:justify-end">
                            {askName && (
                                <Button
                                    variant="outline"
                                    onClick={() => submit(false)}
                                    disabled={processing || blocked !== null}
                                >
                                    Create without deploying
                                </Button>
                            )}
                            <Button
                                onClick={() => submit(true)}
                                disabled={processing || blocked !== null}
                                aria-describedby={
                                    blocked ? 'template-blocked' : undefined
                                }
                            >
                                {processing && <Spinner />}
                                {submitLabel}
                            </Button>
                        </div>
                        {blocked && (
                            <p
                                id="template-blocked"
                                className="type-small text-muted-foreground"
                            >
                                {blocked}
                            </p>
                        )}
                    </div>
                </div>
            </SheetSection>
        </>
    );
}

/**
 * The first sign-in (U27): the default user and password with copy buttons,
 * or where the generated password lives, and the nudge to change it.
 */
function SignInCallout({
    signIn,
}: {
    signIn: App.Data.Templates.TemplateSignInData;
}) {
    return (
        <SheetSection>
            <Callout icon={<KeyRound />} title="Your first sign-in">
                <dl className="flex flex-col gap-1.5">
                    <Credential label="User" value={signIn.user} />
                    {signIn.password !== null ? (
                        <Credential label="Password" value={signIn.password} />
                    ) : (
                        signIn.passwordVariable && (
                            <div className="flex items-baseline gap-3">
                                <dt className="w-20 shrink-0 type-small text-muted-foreground">
                                    Password
                                </dt>
                                <dd className="type-small">
                                    Generated, in the{' '}
                                    <code className="type-mono-small">
                                        {signIn.passwordVariable}
                                    </code>{' '}
                                    variable
                                </dd>
                            </div>
                        )
                    )}
                </dl>
                {signIn.password !== null && (
                    <p>Change the password after the first sign-in.</p>
                )}
            </Callout>
        </SheetSection>
    );
}

function Credential({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex items-center gap-3">
            <dt className="w-20 shrink-0 type-small text-muted-foreground">
                {label}
            </dt>
            <dd className="flex min-w-0 items-center gap-1">
                <code className="truncate type-mono">{value}</code>
                <CopyButton
                    value={value}
                    label={label.toLowerCase()}
                    size="xs"
                />
            </dd>
        </div>
    );
}
