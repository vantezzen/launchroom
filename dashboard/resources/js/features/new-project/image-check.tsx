import { Link, router } from '@inertiajs/react';
import { HardDrive, Plus, X } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import { Logo, hasLogo, logoLabel } from '@/components/logo';
import { FormErrors } from '@/components/patterns/form-errors';
import { Section } from '@/components/patterns/section';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent } from '@/components/ui/collapsible';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Field } from '@/features/add-service/fields';
import {
    StartCommandField,
    commandProblem,
} from '@/features/service-settings/command-fields';
import {
    EMPTY_DRAFT,
    draftPayload,
    draftRows,
} from '@/features/variables/draft';
import {
    DraftVariableActions,
    DraftVariables,
} from '@/features/variables/draft-variables';
import { parseArgv } from '@/lib/argv';
import { readableError } from '@/lib/form-errors';
import { plural } from '@/lib/format';
import { slugFrom } from '@/lib/slug';
import { store } from '@/routes/projects/import/image';
import { index as registriesIndex } from '@/routes/registry-credentials';
import { grammar } from '@/types/grammar.generated';
import { Facts, SettingsTrigger } from './app-card';
import type { BuildFact } from './build-facts';
import { CARD, CheckLayout, ROW, ROWS, serverReason } from './check-layout';
import { connectionKeys } from './database-choice';
import type { DatabaseChoice } from './database-choice';
import { DatabasesSection } from './databases-section';
import { imageLogo } from './image-logo';
import { PortField, useImagePort } from './image-port';
import { needsServer } from './no-server-notice';
import { failureMessage, usePredictedAddresses } from './queries';
import { ServerPicture } from './server-picture';
import { RowIcon } from './switch-row';
import { useDraftDialogs } from './use-draft-dialogs';

type Engine = App.Data.Canvas.DatabaseEngineOptionData;

/** The one service of the page, in the lists that can hold several. */
const APP = 'image';

/**
 * Check and deploy for a Docker image (docs/08 §13.4): the page of a
 * repository with the image and its port instead of a build, and the folders
 * that keep their files.
 */
export function ImageCheck({
    initialImage,
    onImageChange,
    onBack,
    engines,
    readiness,
    room,
}: {
    initialImage: string;
    /** Keeps the image in the address, so a reload comes back to it. */
    onImageChange: (image: string) => void;
    onBack: () => void;
    engines: Engine[];
    readiness: App.Data.Projects.ServerReadinessData;
    room: App.Data.Templates.ServerRoomData | null;
}) {
    const [image, setImage] = useState(initialImage);
    const port = useImagePort(image);
    const { parsed, inspection } = port;
    const suggested =
        inspection?.name ??
        (parsed
            ? slugFrom(parsed.repository.split('/').pop() ?? '', 'app')
            : 'app');
    const [typedName, setTypedName] = useState<string | null>(null);
    const [typedService, setTypedService] = useState<string | null>(null);
    const name = typedName ?? suggested;
    const service = typedService ?? 'web';
    const [command, setCommand] = useState<string | null>(null);
    const [databases, setDatabases] = useState<DatabaseChoice[]>([]);
    const [folders, setFolders] = useState<string[]>([]);
    const [variables, setVariables] = useState(EMPTY_DRAFT);
    const [settings, setSettings] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sentKeys, setSentKeys] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const report = useEffectEvent(onImageChange);

    useEffect(() => {
        report(port.image);
    }, [port.image]);

    const status = inspection?.status ?? null;
    const failure = failureMessage(
        port.error,
        'Reading the image failed. Try again.',
    );
    // The image itself has to be corrected or chosen first.
    const asksImage =
        parsed === null ||
        status === 'not_found' ||
        status === 'needs_sign_in' ||
        failure !== null ||
        errors.image !== undefined ||
        initialImage === '';
    const asksPort =
        inspection !== null &&
        inspection.port === null &&
        status !== 'not_found' &&
        status !== 'needs_sign_in';
    const selected = databases.filter((item) => item.selected);
    const rows = draftRows(variables, {
        found: [],
        required: [],
        generated: [],
        databases: selected.flatMap((item) => {
            const engine = engines.find(
                (option) => option.engine === item.engine,
            );

            return engine
                ? [
                      {
                          engine: item.engine,
                          label: engine.label,
                          keys: connectionKeys(engine, null),
                      },
                  ]
                : [];
        }),
        addresses: {},
    });
    const dialogs = useDraftDialogs(
        [{ id: APP, name: service, draft: variables, rows, scopes: [] }],
        (_, next) => setVariables(next),
    );
    const web = port.port !== null;
    const addresses = usePredictedAddresses(name, [service]);
    const label = parsed
        ? hasLogo(imageLogo(parsed)) && imageLogo(parsed) !== 'docker'
            ? logoLabel(imageLogo(parsed))
            : (parsed.repository.split('/').pop() ?? 'Image')
        : 'Docker image';

    const problem =
        image.trim() === ''
            ? 'Enter an image name'
            : parsed === null && !port.pending
              ? 'Enter an image name such as nginx:alpine'
              : port.pending
                ? 'Reading the image'
                : status === 'needs_sign_in'
                  ? `Needs sign-in details for ${inspection?.registry}`
                  : status === 'not_found'
                    ? 'The image wasn’t found'
                    : (port.problem ??
                      (name.trim() === ''
                          ? 'Give the project a name.'
                          : service.trim() === ''
                            ? 'Give the service a name.'
                            : command !== null && parseArgv(command) === null
                              ? 'A quote in the command is not closed.'
                              : null));

    const submit = (deploy: boolean) => {
        const sent = draftPayload(rows);

        setBusy(true);
        setErrors({});
        setSentKeys(sent.map((item) => item.key));
        router.post(
            store().url,
            {
                name: name.trim(),
                image: port.image,
                serviceName: service.trim(),
                port: port.port ?? null,
                deploy,
                startCommand:
                    command === null || command.trim() === ''
                        ? null
                        : parseArgv(command),
                variables: sent,
                databases: selected.map((item) => ({
                    engine: item.engine,
                    name: item.engine,
                    connectTo: [],
                })),
                folders,
            },
            {
                onError: (failed) => {
                    setErrors(failed);

                    if (failed.serviceName || failed.port) {
                        setSettings(true);
                    }
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const facts: BuildFact[] = parsed
        ? [
              {
                  kind: 'image',
                  label: 'Image',
                  parts: [{ code: port.image }],
              },
              ...(command !== null && command.trim() !== ''
                  ? [
                        {
                            kind: 'start' as const,
                            label: 'Start',
                            parts: ['Runs ', { code: command.trim() }],
                        },
                    ]
                  : []),
              ...(typeof port.port === 'number'
                  ? [
                        {
                            kind: 'check' as const,
                            label: 'Check',
                            parts: [
                                'Waits for an answer on port ',
                                { code: String(port.port) },
                                port.port === inspection?.port
                                    ? ', read from the image'
                                    : ' before it goes live',
                            ],
                        },
                    ]
                  : port.port === null && port.problem === null
                    ? [
                          {
                              kind: 'check' as const,
                              label: 'Check',
                              parts: ['Runs in the background, no address'],
                          },
                      ]
                    : []),
          ]
        : [];
    const portField = (
        <PortField {...port.field} error={errors.port ?? undefined} />
    );
    const variableErrors = Object.fromEntries(
        Object.entries(errors).flatMap(([path, message]) => {
            const key = path.startsWith('variables.')
                ? sentKeys[Number(path.split('.')[1])]
                : undefined;

            return key ? [[key, readableError(path, message)]] : [];
        }),
    );

    return (
        <CheckLayout
            media={
                <Logo
                    key={imageLogo(parsed)}
                    kind={imageLogo(parsed)}
                    size={44}
                    decorative
                    className="animate-enter"
                />
            }
            name={name}
            onNameChange={setTypedName}
            nameError={errors.name}
            source={
                <span className="min-w-0 [overflow-wrap:anywhere]">
                    {image.trim() || 'Docker image'}
                </span>
            }
            change={{ what: 'image', onClick: onBack }}
            picture={
                <ServerPicture
                    apps={[imageLogo(parsed)]}
                    databases={selected.map((item) => item.engine)}
                    reachable={web}
                    reading={port.pending && image.trim() !== ''}
                    hasServer={!needsServer(readiness)}
                />
            }
            addresses={web ? (addresses.data ?? [null]) : null}
            readiness={readiness}
            room={room}
            summary={[
                '1 app',
                ...(selected.length > 0
                    ? [plural(selected.length, 'database')]
                    : []),
            ].join(' and ')}
            problem={problem}
            reason={serverReason(readiness)}
            busy={busy}
            onSubmit={submit}
        >
            <article className="overflow-hidden rounded-[14px] border bg-card shadow-card">
                <Collapsible open={settings} onOpenChange={setSettings}>
                    <div className="flex flex-col px-4 py-4 sm:px-5 sm:py-[18px]">
                        <div className="flex items-center gap-3.5">
                            <Logo
                                kind={imageLogo(parsed)}
                                size={44}
                                decorative
                            />
                            <div className="flex min-w-0 flex-1 flex-col">
                                <h2 className="truncate type-heading">
                                    {label}
                                </h2>
                                <p
                                    className="type-small text-muted-foreground"
                                    role={port.pending ? 'status' : undefined}
                                >
                                    {inspection && !port.pending
                                        ? `${inspection.private ? 'Private' : 'Public'} image on ${inspection.registryLabel}`
                                        : port.pending && parsed
                                          ? 'Reading the image'
                                          : null}
                                </p>
                            </div>
                            <SettingsTrigger open={settings} label="Settings" />
                        </div>
                        <div className="mt-4 flex flex-col gap-4 border-t pt-3.5">
                            {asksImage && (
                                <Field
                                    id="image-reference"
                                    label="Image"
                                    error={errors.image ?? failure ?? undefined}
                                >
                                    <Input
                                        id="image-reference"
                                        value={image}
                                        autoFocus={initialImage === ''}
                                        spellCheck={false}
                                        autoCapitalize="off"
                                        autoCorrect="off"
                                        placeholder="nginx:alpine"
                                        aria-invalid={
                                            status === 'not_found' ||
                                            errors.image
                                                ? true
                                                : undefined
                                        }
                                        aria-describedby="image-status"
                                        className="font-mono text-[13px]"
                                        onChange={(event) =>
                                            setImage(event.target.value)
                                        }
                                    />
                                </Field>
                            )}
                            <div
                                id="image-status"
                                aria-live="polite"
                                className="empty:hidden"
                            >
                                {!port.pending &&
                                    status !== null &&
                                    status !== 'found' && (
                                        <p className="flex items-start gap-2 type-small">
                                            <span className="flex h-4 shrink-0 items-center">
                                                <StatusIcon
                                                    state={
                                                        status === 'not_found'
                                                            ? 'failed'
                                                            : 'warning'
                                                    }
                                                />
                                            </span>
                                            <span>
                                                {inspection?.message}
                                                {status === 'needs_sign_in' && (
                                                    <>
                                                        {' '}
                                                        <Link
                                                            href={registriesIndex()}
                                                            className="font-medium underline underline-offset-4"
                                                        >
                                                            Add sign-in details
                                                        </Link>
                                                    </>
                                                )}
                                            </span>
                                        </p>
                                    )}
                            </div>
                            {facts.length > 0 && <Facts facts={facts} />}
                            {port.pending && parsed && (
                                <p className="flex items-center gap-2.5 type-body text-muted-foreground">
                                    <Spinner className="size-3.5" />
                                    Looking for the port it listens on
                                </p>
                            )}
                            {asksPort && portField}
                        </div>
                    </div>
                    <CollapsibleContent className="divide-y border-t">
                        <div className="px-5 py-4">
                            <Field
                                id="image-service-name"
                                label="Service name"
                                error={errors.serviceName}
                            >
                                <Input
                                    id="image-service-name"
                                    value={service}
                                    maxLength={63}
                                    aria-invalid={
                                        errors.serviceName ? true : undefined
                                    }
                                    onChange={(event) =>
                                        setTypedService(event.target.value)
                                    }
                                />
                            </Field>
                        </div>
                        <StartCommandField
                            kind="image"
                            detected={null}
                            value={command}
                            onChange={setCommand}
                            error={
                                errors.startCommand ??
                                commandProblem(command) ??
                                undefined
                            }
                        />
                        {inspection !== null && inspection.port !== null && (
                            <div className="px-5 py-4">{portField}</div>
                        )}
                    </CollapsibleContent>
                </Collapsible>
            </article>

            <StorageSection
                folders={folders}
                onChange={setFolders}
                error={
                    Object.entries(errors).find(([path]) =>
                        path.startsWith('folders'),
                    )?.[1]
                }
            />

            <DatabasesSection
                engines={engines}
                databases={databases}
                onChange={setDatabases}
                apps={[{ id: APP, name: service }]}
                recommended={[]}
                empty="No database added"
            />

            <Section
                title="Variables"
                actions={
                    rows.length > 0 && (
                        <DraftVariableActions
                            onPaste={() => dialogs.paste()}
                            onAdd={() => dialogs.add()}
                        />
                    )
                }
            >
                <DraftVariables
                    id="variable"
                    className={CARD}
                    rows={rows}
                    draft={variables}
                    onChange={setVariables}
                    errors={variableErrors}
                    empty="No variables added"
                    actions={
                        <DraftVariableActions
                            onPaste={() => dialogs.paste()}
                            onAdd={() => dialogs.add()}
                        />
                    }
                />
            </Section>

            <FormErrors
                title="The project wasn’t created"
                errors={errors}
                shown={[
                    'name',
                    'image',
                    'serviceName',
                    'port',
                    'folders',
                    'folders.*',
                    ...(settings ? ['startCommand', 'startCommand.*'] : []),
                    ...sentKeys.flatMap((key, index) =>
                        rows.some(
                            (row) => row.key === key && row.kind === 'value',
                        )
                            ? [`variables.${index}.*`]
                            : [],
                    ),
                ]}
            />
            {dialogs.dialogs}
        </CheckLayout>
    );
}

/** Folders of the image that keep their files, one volume each. */
function StorageSection({
    folders,
    onChange,
    error,
}: {
    folders: string[];
    onChange: (folders: string[]) => void;
    error?: string;
}) {
    const [adding, setAdding] = useState(false);

    return (
        <Section title="Storage">
            <div className={ROWS}>
                <div className={ROW}>
                    <RowIcon>
                        <HardDrive />
                    </RowIcon>
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="type-label">
                            Keep files between deploys
                        </span>
                        <span className="type-small text-muted-foreground">
                            {folders.length === 0
                                ? 'No folder added'
                                : plural(folders.length, 'folder')}
                        </span>
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={folders.length >= 8}
                        onClick={() => setAdding(true)}
                    >
                        <Plus aria-hidden="true" />
                        Add folder
                    </Button>
                </div>
                {folders.map((folder) => (
                    <div
                        key={folder}
                        className="flex items-center gap-3 py-2 pr-4 pl-[62px]"
                    >
                        <code className="min-w-0 flex-1 type-mono-small [overflow-wrap:anywhere]">
                            {folder}
                        </code>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Remove ${folder}`}
                            onClick={() =>
                                onChange(
                                    folders.filter((item) => item !== folder),
                                )
                            }
                        >
                            <X aria-hidden="true" />
                        </Button>
                    </div>
                ))}
            </div>
            {error && (
                <p role="alert" className="type-small text-status-error">
                    {error}
                </p>
            )}
            <Dialog open={adding} onOpenChange={setAdding}>
                <DialogContent className="sm:max-w-md">
                    <DialogTitle>Add a folder</DialogTitle>
                    <DialogDescription>
                        Its files stay on the server when a new version is
                        deployed.
                    </DialogDescription>
                    <AddFolderForm
                        taken={folders}
                        onAdd={(folder) => {
                            onChange([...folders, folder]);
                            setAdding(false);
                        }}
                    />
                </DialogContent>
            </Dialog>
        </Section>
    );
}

function AddFolderForm({
    taken,
    onAdd,
}: {
    taken: string[];
    onAdd: (folder: string) => void;
}) {
    const [folder, setFolder] = useState('');
    const value = folder.trim();
    const problem =
        value === ''
            ? null
            : !grammar.containerPath.test(value)
              ? 'An absolute path inside the container, like /app/data.'
              : taken.includes(value)
                ? 'This folder is added already.'
                : null;

    return (
        <form
            className="flex flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();

                if (value !== '' && problem === null) {
                    onAdd(value);
                }
            }}
        >
            <Field
                id="image-folder"
                label="Folder in the container"
                helper="The image’s documentation names it, often /data."
                error={problem ?? undefined}
            >
                <Input
                    id="image-folder"
                    autoFocus
                    value={folder}
                    placeholder="/data"
                    autoComplete="off"
                    spellCheck={false}
                    className="font-mono text-[13px]"
                    onChange={(event) => setFolder(event.target.value)}
                />
            </Field>
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    disabled={value === '' || problem !== null}
                >
                    Add folder
                </Button>
            </DialogFooter>
        </form>
    );
}
