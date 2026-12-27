import { Check, CircleCheck, TriangleAlert } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatMemory } from '@/lib/format';
import { cn } from '@/lib/utils';
import { isOpen } from './plan';
import { sourceLabel } from './sources';
import type { SourceKind } from './sources';

type Question = App.Data.Imports.NeedsYouQuestion;
type Choice = App.Enums.Imports.NeedsYouChoice;

/**
 * What an answer sends. A pasted value goes to the dashboard as `value`
 * and is sealed into the run's vault there; the browser never gets it back.
 */
export type Answer = {
    questionId: string;
    choice: Choice;
    value?: string;
    text?: string;
    serverId?: string;
    repositoryId?: string;
};

export type RepositoryOption = { id: string; name: string };

type AnswerProps = {
    question: Question;
    source: SourceKind;
    onAnswer: (answer: Answer) => void;
    busy?: boolean;
    repositories?: RepositoryOption[];
    /** The team's app servers' public addresses, for a source's IP allow list. */
    serverIps?: string[];
};

/** The unlock step per platform, for `reach_database`. */
const UNLOCK: Record<App.Enums.Imports.DataUnlock, string[]> = {
    dokploy_external_port: [
        'Open the database in Dokploy.',
        'Under External credentials, set an external port and save.',
    ],
    coolify_make_public: [
        'Open the database in Coolify.',
        'Turn on Make it publicly available and save.',
    ],
    railway_public_networking: [
        'Open the database service in Railway.',
        'Under Settings, Networking, turn on public networking (TCP proxy).',
    ],
    secret_connection_string: [
        'Its connection string is a secret variable, and the platform never hands those out.',
        'Make a dump at the database’s provider (pg_dump), then upload it here.',
    ],
    netlify_database_owner: [
        'This token can only read the database’s read-only connection.',
        'Create the token as an owner of the Netlify team and reconnect, or upload a dump of the database.',
    ],
    heroku_pg_backups: [
        'The database runs in a Private Space, so it isn’t reachable from outside Heroku.',
        'Capture a backup with heroku pg:backups:capture --app <app>.',
        'Paste the link heroku pg:backups:url --app <app> prints below, or download the backup with heroku pg:backups:download and upload it.',
    ],
    render_ip_allow_list: [
        'Open the database in Render and go to Networking, Access Control.',
        'Add the public IP address of each launchroom server that may get the database, then check again.',
    ],
    caprover_port_mapping: [
        'Open the database app in CapRover and go to App Configs, Port Mapping.',
        'Map its port (5432 for Postgres) to a free port of the server, save and update, then check again.',
    ],
    portainer_publish_port: [
        'The database container publishes no port on its Docker host.',
        'Recreate it in Portainer with its port published (Network ports configuration), then check again, or upload a dump of it.',
    ],
    fly_proxy: [
        'The database lives on the Fly.io organization’s private network, which launchroom can’t reach.',
        'Open it on your computer with fly mpg proxy (Managed Postgres) or fly proxy 5432 -a <app> (a Fly Postgres app).',
        'Dump it with pg_dump -Fc through that port and upload the file, or paste a link to the dump below.',
    ],
    supabase_network_restrictions: [
        'Open the project at Supabase and go to Database Settings, Network Restrictions.',
        'Add the public IPv4 address of each launchroom server that may get the database, then check again.',
    ],
    docker_host_dump: [
        'The database is a container on your server that launchroom’s apps can’t reach.',
        'Dump it on the server, for example docker exec <container> pg_dump -Fc -U <user> <database> > db.dump, then upload the file here.',
    ],
};

/**
 * "Needs input" in Review (docs/notes 04 §4): only the decisions, each with
 * its one answer inline. Open questions first with an amber ⚠; answered
 * ones fold to a ✓ line with Change. Nothing renders when nothing is asked.
 */
export function NeedsYouList({
    questions,
    source,
    onAnswer,
    busy = false,
    repositories,
    serverIps,
    className,
}: {
    questions: Question[];
    source: SourceKind;
    onAnswer: (answer: Answer) => void;
    busy?: boolean;
    repositories?: RepositoryOption[];
    serverIps?: string[];
    className?: string;
}) {
    const headingId = useId();
    const open = questions.filter(isOpen);
    const settled = questions.filter((question) => !isOpen(question));

    if (questions.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby={headingId}
            className={cn(
                'overflow-hidden rounded-xl border bg-card shadow-card',
                className,
            )}
        >
            <header className="flex flex-col gap-0.5 px-4 pt-3.5 pb-3 sm:px-5">
                <h3
                    id={headingId}
                    className="flex items-baseline gap-2 type-heading"
                >
                    Needs input{' '}
                    <span className="type-label text-muted-foreground tabular-nums">
                        {open.length}
                    </span>
                </h3>
                {settled.length > 0 && (
                    <p className="type-small text-muted-foreground">
                        {open.length === 0
                            ? 'Everything is answered.'
                            : `${settled.length} answered`}
                    </p>
                )}
            </header>
            <ul className="flex flex-col border-t">
                {[...open, ...settled].map((question) => (
                    <li key={question.id} className="border-b last:border-b-0">
                        <QuestionRow
                            question={question}
                            source={source}
                            onAnswer={onAnswer}
                            busy={busy}
                            repositories={repositories}
                            serverIps={serverIps}
                        />
                    </li>
                ))}
            </ul>
        </section>
    );
}

function QuestionRow(props: AnswerProps) {
    const { question } = props;
    const open = isOpen(question);
    const [editing, setEditing] = useState(false);
    const showControl = open || editing;

    return (
        <div className="flex flex-col gap-3 px-4 py-3.5 sm:px-5">
            <div className="flex items-start gap-3">
                {open ? (
                    <TriangleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-4 shrink-0 text-status-progress"
                    />
                ) : (
                    <CircleCheck
                        aria-hidden="true"
                        className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    />
                )}
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <p className="type-body font-medium [overflow-wrap:anywhere]">
                        <span className="sr-only">
                            {open ? 'Needs input: ' : 'Answered: '}
                        </span>
                        {question.title}
                    </p>
                    {!showControl ? (
                        <p className="type-small text-muted-foreground">
                            {answerSummary(question)}
                        </p>
                    ) : (
                        question.detail && (
                            <p className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                                {question.detail}
                            </p>
                        )
                    )}
                </div>
                {!open && (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing(!editing)}
                        aria-expanded={editing}
                    >
                        {editing ? 'Done' : 'Change'}
                    </Button>
                )}
            </div>
            {showControl && (
                <div className="sm:pl-7">
                    <AnswerControl
                        {...props}
                        onAnswer={(answer) => {
                            setEditing(false);
                            props.onAnswer(answer);
                        }}
                    />
                </div>
            )}
        </div>
    );
}

/** One component per question type (proposal §7.3). */
function AnswerControl(props: AnswerProps) {
    switch (props.question.type) {
        case 'value_unknown':
            return <ValueUnknown {...props} />;
        case 'choose_server':
            return <ChooseServer {...props} />;
        case 'name_taken':
            return <NameTaken {...props} />;
        case 'domain_taken':
            return (
                <Choices
                    {...props}
                    options={[
                        { choice: 'leave', label: 'Leave it there' },
                        { choice: 'move_here', label: 'Move it here' },
                    ]}
                />
            );
        case 'reach_database':
            return <ReachDatabase {...props} />;
        case 'registry_credentials':
            return (
                <Choices
                    {...props}
                    lead={
                        props.question.registry && (
                            <p className="type-small text-muted-foreground">
                                Add sign-in details for{' '}
                                <code className="type-mono-small text-foreground">
                                    {props.question.registry}
                                </code>{' '}
                                under Settings, Registries.
                            </p>
                        )
                    }
                    options={[
                        { choice: 'credentials_added', label: 'Check again' },
                    ]}
                />
            );
        case 'volume_data':
            return <VolumeData {...props} />;
        case 'persistent_redis':
            return (
                <Choices
                    {...props}
                    options={[
                        { choice: 'copy', label: 'Copy its data' },
                        {
                            choice: 'upload',
                            label: 'Upload an RDB file after the import',
                        },
                        { choice: 'start_empty', label: 'Start empty' },
                        {
                            choice: 'keep_at_source',
                            label: `Keep it on ${sourceLabel(props.source)}`,
                        },
                    ]}
                />
            );
        case 'redis_data':
            return (
                <Choices
                    {...props}
                    options={[
                        { choice: 'start_empty', label: 'Start empty' },
                        { choice: 'copy', label: 'Copy its data' },
                    ]}
                />
            );
        case 'unsupported_extension':
            return (
                <Choices
                    {...props}
                    options={[
                        {
                            choice: 'without_extension',
                            label: 'Import without it',
                        },
                        {
                            choice: 'keep_at_source',
                            label: `Keep it on ${sourceLabel(props.source)}`,
                        },
                    ]}
                />
            );
        case 'cron_schedule':
            return <CronSchedule {...props} />;
        case 'pick_repository':
            return <PickRepository {...props} />;
        case 'bucket_keys':
            return <BucketKeys {...props} />;
        case 'bucket_home':
            return (
                <Choices
                    {...props}
                    options={[
                        { choice: 'copy', label: 'Copy them to your server' },
                        {
                            choice: 'use_at_provider',
                            label: 'Keep them where they are and use them from there',
                        },
                    ]}
                />
            );
    }
}

/**
 * bucket_keys (D144): an access key that can read the bucket, sealed with
 * its secret the moment it arrives, or keep the files at the source.
 */
function BucketKeys({ question, source, onAnswer, busy }: AnswerProps) {
    const [keyId, setKeyId] = useState('');
    const [secret, setSecret] = useState('');
    const id = useId();

    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(event) => {
                event.preventDefault();

                if (keyId !== '' && secret !== '') {
                    onAnswer({
                        questionId: question.id,
                        choice: 'provide_keys',
                        text: keyId,
                        value: secret,
                    });
                    setSecret('');
                }
            }}
        >
            <p className="type-small text-muted-foreground">
                Read access is enough. launchroom seals the keys right away,
                uses them only for this copy and never shows them again.
            </p>
            <div className="grid gap-2 sm:grid-cols-2">
                <Input
                    id={`${id}-key`}
                    aria-label="Access key ID"
                    placeholder="Access key ID"
                    autoComplete="off"
                    spellCheck={false}
                    value={keyId}
                    onChange={(event) => setKeyId(event.target.value.trim())}
                    className="font-mono"
                />
                <PasswordInput
                    id={`${id}-secret`}
                    aria-label="Secret access key"
                    placeholder="Secret access key"
                    autoComplete="off"
                    spellCheck={false}
                    value={secret}
                    onChange={(event) => setSecret(event.target.value)}
                    className="font-mono"
                />
            </div>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    size="sm"
                    disabled={busy || keyId === '' || secret === ''}
                >
                    Copy with these keys
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    disabled={busy}
                    onClick={() =>
                        onAnswer({
                            questionId: question.id,
                            choice: 'keep_at_source',
                        })
                    }
                >
                    Keep the files on {sourceLabel(source)}
                </Button>
            </div>
        </form>
    );
}

function Choices({
    question,
    onAnswer,
    busy,
    options,
    lead,
}: AnswerProps & {
    options: { choice: Choice; label: string }[];
    lead?: ReactNode;
}) {
    const current = question.answer?.choice ?? question.default ?? undefined;

    return (
        <div className="flex flex-col gap-2.5">
            {lead}
            <div className="flex flex-wrap gap-2">
                {options
                    .filter((option) =>
                        question.choices.includes(option.choice),
                    )
                    .map((option, index) => (
                        <Button
                            key={option.choice}
                            size="sm"
                            variant={
                                current === option.choice ||
                                (!current && index === 0)
                                    ? 'default'
                                    : 'outline'
                            }
                            disabled={busy}
                            onClick={() =>
                                onAnswer({
                                    questionId: question.id,
                                    choice: option.choice,
                                })
                            }
                        >
                            {question.answer?.choice === option.choice && (
                                <Check aria-hidden="true" />
                            )}
                            {option.label}
                        </Button>
                    ))}
            </div>
        </div>
    );
}

/**
 * volume_data: upload, start empty, or, when the old platform runs on the
 * same server, copy its volume there (D142). The copy reads the volume
 * while the containers using it are stopped, so the user types its name
 * to confirm.
 */
function VolumeData(props: AnswerProps) {
    const { question, onAnswer, busy } = props;
    const [typed, setTyped] = useState('');
    const id = useId();
    const volume = question.volume;
    const copying = question.answer?.choice === 'copy_from_server';
    const choices = (
        <Choices
            {...props}
            options={[
                { choice: 'upload', label: 'Upload files after the import' },
                { choice: 'start_empty', label: 'Start empty' },
            ]}
        />
    );

    if (!volume || !question.choices.includes('copy_from_server')) {
        return choices;
    }

    return (
        <div className="flex flex-col gap-3">
            {copying ? (
                <p className="flex items-center gap-1.5 type-small">
                    <Check aria-hidden="true" className="size-4" />
                    Copies <code className="type-mono-small">
                        {volume}
                    </code>{' '}
                    from the server.
                </p>
            ) : (
                <form
                    className="flex flex-col gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (typed === volume) {
                            onAnswer({
                                questionId: question.id,
                                choice: 'copy_from_server',
                                text: typed,
                            });
                        }
                    }}
                >
                    <label
                        htmlFor={id}
                        className="type-small text-muted-foreground"
                    >
                        Stop the containers that use it on{' '}
                        {props.source === 'docker_host'
                            ? 'the server'
                            : sourceLabel(props.source)}{' '}
                        first: launchroom reads it without changing it and
                        refuses while one runs. Type{' '}
                        <code className="type-mono-small text-foreground">
                            {volume}
                        </code>{' '}
                        to copy it.
                    </label>
                    <div className="flex flex-col gap-2 sm:flex-row">
                        <Input
                            id={id}
                            autoComplete="off"
                            spellCheck={false}
                            value={typed}
                            onChange={(event) => setTyped(event.target.value)}
                            className="min-w-0 flex-1 font-mono"
                        />
                        <Button
                            type="submit"
                            size="sm"
                            className="h-9"
                            disabled={busy || typed !== volume}
                        >
                            Copy from the server
                        </Button>
                    </div>
                </form>
            )}
            {choices}
        </div>
    );
}

function ValueUnknown({ question, onAnswer, busy }: AnswerProps) {
    const [value, setValue] = useState('');
    const id = useId();

    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(event) => {
                event.preventDefault();

                if (value !== '') {
                    onAnswer({
                        questionId: question.id,
                        choice: 'provide_value',
                        value,
                    });
                    setValue('');
                }
            }}
        >
            <label htmlFor={id} className="type-small text-muted-foreground">
                launchroom seals it right away and never shows it again.
            </label>
            <div className="flex flex-col gap-2 sm:flex-row">
                <div className="min-w-0 flex-1">
                    <PasswordInput
                        id={id}
                        aria-label={`Value of ${question.variable ?? 'the variable'}`}
                        autoComplete="off"
                        spellCheck={false}
                        value={value}
                        onChange={(event) => setValue(event.target.value)}
                        className="font-mono"
                    />
                </div>
                <div className="flex gap-2">
                    <Button
                        type="submit"
                        size="sm"
                        className="h-9"
                        disabled={busy || value === ''}
                    >
                        Use this value
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-9"
                        disabled={busy}
                        onClick={() =>
                            onAnswer({
                                questionId: question.id,
                                choice: 'leave_empty',
                            })
                        }
                    >
                        Leave empty
                    </Button>
                </div>
            </div>
        </form>
    );
}

function ChooseServer({ question, onAnswer, busy }: AnswerProps) {
    const chosen = question.answer?.serverId ?? null;
    const name = useId();

    if (question.servers.length === 0) {
        return (
            <p className="type-small text-muted-foreground">
                No server runs apps yet. Add one, then come back here.
            </p>
        );
    }

    return (
        <div
            role="radiogroup"
            aria-label="Server"
            className="grid gap-2 sm:grid-cols-2"
        >
            {question.servers.map((server) => (
                <label
                    key={server.id}
                    className={cn(
                        'flex cursor-pointer items-center gap-3 rounded-lg border bg-card px-3.5 py-2.5 transition-colors duration-fast',
                        'has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring',
                        chosen === server.id
                            ? 'border-foreground'
                            : 'hover:border-border-strong',
                        busy && 'pointer-events-none opacity-60',
                    )}
                >
                    <input
                        type="radio"
                        name={name}
                        className="sr-only"
                        checked={chosen === server.id}
                        onChange={() =>
                            onAnswer({
                                questionId: question.id,
                                choice: 'use_server',
                                serverId: server.id,
                            })
                        }
                    />
                    <span className="flex min-w-0 flex-1 flex-col">
                        <span className="truncate type-label">
                            {server.name}
                        </span>
                        <span className="type-small text-muted-foreground">
                            {roomLine(server)}
                        </span>
                    </span>
                    {chosen === server.id && (
                        <Check aria-hidden="true" className="size-4 shrink-0" />
                    )}
                </label>
            ))}
        </div>
    );
}

function NameTaken({ question, onAnswer, busy }: AnswerProps) {
    const [name, setName] = useState(question.answer?.text ?? '');
    const id = useId();

    return (
        <form
            className="flex flex-col gap-2 sm:flex-row sm:items-end"
            onSubmit={(event) => {
                event.preventDefault();

                if (name.trim() !== '') {
                    onAnswer({
                        questionId: question.id,
                        choice: 'rename',
                        text: name.trim(),
                    });
                }
            }}
        >
            <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                <label
                    htmlFor={id}
                    className="type-small text-muted-foreground"
                >
                    Project name
                </label>
                <Input
                    id={id}
                    value={name}
                    placeholder={question.suggestion ?? undefined}
                    onChange={(event) => setName(event.target.value)}
                />
            </div>
            <div className="flex gap-2">
                <Button
                    type="submit"
                    size="sm"
                    className="h-9"
                    disabled={busy || name.trim() === ''}
                >
                    Rename
                </Button>
                {question.suggestion && (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-9"
                        disabled={busy}
                        onClick={() =>
                            onAnswer({
                                questionId: question.id,
                                choice: 'use_suggested_name',
                            })
                        }
                    >
                        Use {question.suggestion}
                    </Button>
                )}
            </div>
        </form>
    );
}

function ReachDatabase(props: AnswerProps) {
    const steps = props.question.unlock ? UNLOCK[props.question.unlock] : [];

    return (
        <div className="flex flex-col gap-3">
            {steps.length > 0 && (
                <ol className="flex flex-col gap-1.5 rounded-lg bg-recessed px-3.5 py-3">
                    {steps.map((step, index) => (
                        <li
                            key={step}
                            className="flex items-start gap-2.5 type-small"
                        >
                            <span
                                aria-hidden="true"
                                className="flex size-4 shrink-0 items-center justify-center rounded-full border text-[10px] text-muted-foreground tabular-nums"
                            >
                                {index + 1}
                            </span>
                            <span className="flex min-w-0 flex-col gap-1.5">
                                {step}
                                {(props.question.unlock ===
                                    'render_ip_allow_list' ||
                                    props.question.unlock ===
                                        'supabase_network_restrictions') &&
                                    index === steps.length - 1 &&
                                    (props.serverIps ?? []).length > 0 && (
                                        <ServerIps
                                            ips={props.serverIps ?? []}
                                        />
                                    )}
                            </span>
                        </li>
                    ))}
                </ol>
            )}
            <Choices
                {...props}
                options={[
                    { choice: 'check_again', label: 'Check again' },
                    {
                        choice: 'upload',
                        label: props.question.choices.includes('check_again')
                            ? 'Upload a dump instead'
                            : 'Upload a dump',
                    },
                    { choice: 'start_empty', label: 'Start empty' },
                ]}
            />
            {props.question.choices.includes('backup_link') && (
                <BackupLink {...props} />
            )}
        </div>
    );
}

/**
 * A link to a dump the user made at the source (Heroku `pg:backups:url`):
 * the server downloads it once. The link carries access, so it is sealed
 * like a pasted value and never shown again.
 */
function BackupLink({ question, source, onAnswer, busy }: AnswerProps) {
    const [link, setLink] = useState('');
    const id = useId();
    const chosen = question.answer?.choice === 'backup_link';

    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(event) => {
                event.preventDefault();

                if (link.trim() !== '') {
                    onAnswer({
                        questionId: question.id,
                        choice: 'backup_link',
                        value: link.trim(),
                    });
                    setLink('');
                }
            }}
        >
            <label htmlFor={id} className="type-small text-muted-foreground">
                {chosen
                    ? 'Copies from the link you pasted. Paste another to replace it.'
                    : source === 'heroku'
                      ? 'Or paste the link heroku pg:backups:url prints for a fresh backup.'
                      : 'Or paste a link to a dump of it.'}
            </label>
            <div className="flex flex-col gap-2 sm:flex-row">
                <div className="min-w-0 flex-1">
                    <PasswordInput
                        id={id}
                        aria-label="Link to a dump"
                        autoComplete="off"
                        spellCheck={false}
                        placeholder="https://"
                        value={link}
                        onChange={(event) => setLink(event.target.value)}
                        className="font-mono"
                    />
                </div>
                <Button
                    type="submit"
                    size="sm"
                    variant={chosen ? 'default' : 'outline'}
                    className="h-9"
                    disabled={busy || link.trim() === ''}
                >
                    {chosen && <Check aria-hidden="true" />}
                    Copy from this link
                </Button>
            </div>
        </form>
    );
}

/** The servers' public addresses to add to a source's allow list, with copy. */
function ServerIps({ ips }: { ips: string[] }) {
    return (
        <span className="flex flex-wrap items-center gap-1.5">
            <span className="text-muted-foreground">
                {ips.length === 1 ? 'Your server:' : 'Your servers:'}
            </span>
            {ips.map((ip) => (
                <span
                    key={ip}
                    className="inline-flex items-center gap-0.5 rounded-md border bg-card py-0.5 pr-0.5 pl-2"
                >
                    <code className="type-mono-small">{ip}</code>
                    <CopyButton value={ip} label={`address ${ip}`} size="xs" />
                </span>
            ))}
        </span>
    );
}

function CronSchedule({ question, source, onAnswer, busy }: AnswerProps) {
    const [cron, setCron] = useState(
        question.answer?.text ?? question.suggestion ?? '',
    );
    const id = useId();

    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(event) => {
                event.preventDefault();

                if (cron.trim() !== '') {
                    onAnswer({
                        questionId: question.id,
                        choice: 'set_schedule',
                        text: cron.trim(),
                    });
                }
            }}
        >
            {question.command && (
                <code className="self-start rounded-md bg-recessed px-2 py-1 type-mono-small [overflow-wrap:anywhere]">
                    {question.command}
                </code>
            )}
            <label htmlFor={id} className="type-small text-muted-foreground">
                Schedule, five cron fields in UTC
            </label>
            <div className="flex flex-col gap-2 sm:flex-row">
                <Input
                    id={id}
                    value={cron}
                    placeholder="0 3 * * *"
                    spellCheck={false}
                    onChange={(event) => setCron(event.target.value)}
                    className="font-mono sm:max-w-56"
                />
                <div className="flex gap-2">
                    <Button
                        type="submit"
                        size="sm"
                        className="h-9"
                        disabled={busy || cron.trim() === ''}
                    >
                        Set schedule
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-9"
                        disabled={busy}
                        onClick={() =>
                            onAnswer({
                                questionId: question.id,
                                choice: 'keep_at_source',
                            })
                        }
                    >
                        Keep it on {sourceLabel(source)}
                    </Button>
                </div>
            </div>
        </form>
    );
}

function PickRepository({
    question,
    onAnswer,
    busy,
    repositories = [],
}: AnswerProps) {
    if (repositories.length === 0) {
        return (
            <p className="type-small text-muted-foreground">
                Connect {question.repository ?? 'the repository'} under
                Settings, Git, then come back here.
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-2.5">
            <div className="flex flex-wrap gap-2">
                {repositories.map((repository) => (
                    <Button
                        key={repository.id}
                        size="sm"
                        variant={
                            question.answer?.repositoryId === repository.id
                                ? 'default'
                                : 'outline'
                        }
                        disabled={busy}
                        onClick={() =>
                            onAnswer({
                                questionId: question.id,
                                choice: 'pick_repository',
                                repositoryId: repository.id,
                            })
                        }
                        className="font-mono"
                    >
                        {repository.name}
                    </Button>
                ))}
            </div>
        </div>
    );
}

/** "3.2 GB memory and 40 GB disk free". */
function roomLine(server: App.Data.Imports.ImportServerData): string {
    const parts = [
        server.freeMemoryMb !== null &&
            `${formatMemory(server.freeMemoryMb)} memory`,
        server.freeDiskMb !== null && `${formatMemory(server.freeDiskMb)} disk`,
    ].filter(Boolean);

    return parts.length === 0
        ? 'Free room not known yet'
        : `${parts.join(' and ')} free`;
}

/** The answer in words, for a settled row. */
function answerSummary(question: Question): string {
    const answer = question.answer;

    if (!answer) {
        if (question.type === 'redis_data') {
            return 'Starts empty';
        }

        if (question.type === 'bucket_home') {
            return 'Copied to your server';
        }

        return question.type === 'name_taken'
            ? `Uses ${question.suggestion ?? 'the next free name'}`
            : 'Stays where it is';
    }

    switch (answer.choice) {
        case 'provide_value':
            return 'Value pasted and sealed';
        case 'leave_empty':
            return 'Left empty';
        case 'use_server':
            return `Runs on ${question.servers.find((server) => server.id === answer.serverId)?.name ?? 'the chosen server'}`;
        case 'use_suggested_name':
            return `Uses ${question.suggestion ?? 'the suggested name'}`;
        case 'rename':
            return `Named ${answer.text ?? ''}`;
        case 'leave':
            return 'Stays where it is';
        case 'move_here':
            return 'Moves to the imported project';
        case 'check_again':
            return 'Checks again when the import starts';
        case 'backup_link':
            return 'Copies from the link you pasted';
        case 'upload':
            return 'You upload it after the import';
        case 'start_empty':
            return 'Starts empty';
        case 'credentials_added':
            return 'Sign-in details added';
        case 'keep_at_source':
            return 'Stays at the source';
        case 'without_extension':
            return 'Imported without the extension';
        case 'set_schedule':
            return `Runs on ${answer.text ?? 'the schedule you set'}`;
        case 'pick_repository':
            return 'Repository picked';
        case 'copy':
            return 'Its data is copied';
        case 'provide_keys':
            return 'Keys pasted and sealed';
        case 'copy_from_server':
            return `Copies ${answer.text ?? 'the volume'} from the server`;
        case 'use_at_provider':
            return 'Stays at the provider, used from there in production';
    }
}
