import { useState } from 'react';
import type { FormEvent } from 'react';
import { OptionCards } from '@/components/patterns/option-cards';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { parseArgv } from '@/lib/argv';
import { PortField, useImagePort } from '@/features/new-project/image-port';
import { StoragePicker } from '@/features/storage/storage-picker';
import { ConnectTo } from './connect-to';
import type { Consumer } from './connect-to';
import { EngineTiles } from './engine-tiles';
import { Field, suggestName } from './fields';
import { ProcessFields } from './process-fields';
import {
    isProcessComplete,
    newProcess,
    processProblems,
} from './process-value';
import { scheduleInput } from '@/features/service-settings/schedule-value';
import type { SubmitService } from './types';

/** An app or image service a worker or cron job can run the image of. */
export type ProcessParent = {
    id: string;
    name: string;
    kind: 'app' | 'image';
    /** Its glyph key ("laravel"), for the example command. */
    logo?: string | null;
};

type FormProps = {
    submit: SubmitService;
    processing: boolean;
    errors: Record<string, string>;
};

/**
 * A prebuilt image: reference and the port it declares (mirrored and digest-pinned on deploy).
 */
export function ImageForm({
    submit,
    processing,
    errors,
    project,
}: FormProps & {
    /** Whose registry sign-ins read the image. */
    project: string;
}) {
    const [image, setImage] = useState('');
    const [name, setName] = useState('');
    const [nameTouched, setNameTouched] = useState(false);
    const { port, pending, parsed, problem, field } = useImagePort(
        image,
        project,
    );
    const ready = parsed !== null && !pending && problem === null;

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();

        if (!ready || port === undefined) {
            return;
        }

        submit({
            kind: 'image',
            name: name || suggestName(image),
            image,
            port,
        });
    };

    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <Field
                id="add-image-reference"
                label="Image"
                helper="A tag or a digest, e.g. ghcr.io/umami-software/umami:postgresql-latest."
                error={errors.image ?? errors.reference ?? errors.source}
            >
                <Input
                    id="add-image-reference"
                    required
                    autoFocus
                    spellCheck={false}
                    value={image}
                    placeholder="nginx:1.27"
                    className="font-mono text-[13px]"
                    onChange={(event) => {
                        setImage(event.target.value.trim());
                        if (!nameTouched) {
                            setName(suggestName(event.target.value.trim()));
                        }
                    }}
                />
            </Field>
            <Field id="add-image-name" label="Service name" error={errors.name}>
                <Input
                    id="add-image-name"
                    required
                    maxLength={63}
                    value={name}
                    onChange={(event) => {
                        setName(event.target.value);
                        setNameTouched(true);
                    }}
                />
            </Field>
            {parsed && (
                <PortField {...field} id="add-image-port" error={errors.port} />
            )}
            <div className="flex justify-end">
                <Button type="submit" disabled={processing || !ready}>
                    Add service
                </Button>
            </div>
        </form>
    );
}

/**
 * A database engine with a version (credentials and a volume per environment).
 */
export function DatabaseForm({
    submit,
    processing,
    errors,
    engines,
    consumers = [],
    initialFlavour,
}: FormProps & {
    engines: App.Data.Canvas.DatabaseEngineOptionData[];
    /** The flavour picked when the form opens (the design gallery). */
    initialFlavour?: App.Enums.DatabaseFlavour;
    /** Services that can use the new database ("Connect it to…"). */
    consumers?: Consumer[];
}) {
    const [connectTo, setConnectTo] = useState<string[]>(() =>
        consumers.length === 1 ? [consumers[0].id] : [],
    );
    const [engine, setEngine] = useState(engines[0]);
    const [version, setVersion] = useState(
        (initialFlavour &&
            engines[0]?.flavours.find((item) => item.flavour === initialFlavour)
                ?.versions[0]) ||
            (engines[0]?.defaultVersion ?? ''),
    );
    // D132: the engine's image with extensions built in ('' = the plain image).
    const [flavour, setFlavour] = useState<App.Enums.DatabaseFlavour | ''>(
        initialFlavour ?? '',
    );
    const flavourOption = engine?.flavours.find(
        (option) => option.flavour === flavour,
    );
    const versions = flavourOption?.versions ?? engine?.versions ?? [];
    const recommended = versions[0] ?? engine?.defaultVersion;
    const [name, setName] = useState<string>(engines[0]?.engine ?? '');
    const [nameTouched, setNameTouched] = useState(false);
    const [storage, setStorage] = useState<string | null>(null);

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();

        if (engine) {
            submit({
                kind: 'database',
                name,
                engine: engine.engine,
                version,
                flavour: flavour === '' ? undefined : flavour,
                connectTo: connectTo.length > 0 ? connectTo : undefined,
                storage: storage ?? undefined,
            });
        }
    };

    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <fieldset className="grid gap-2">
                <legend className="mb-2 type-label">Engine</legend>
                <EngineTiles
                    engines={engines}
                    value={engine?.engine ?? null}
                    onChange={(option) => {
                        setEngine(option);
                        setVersion(option.defaultVersion);
                        setFlavour('');
                        if (!nameTouched) {
                            setName(option.engine);
                        }
                    }}
                />
            </fieldset>
            {engine && engine.flavours.length > 0 && (
                <fieldset className="grid gap-2">
                    <legend className="mb-2 type-label">Extensions</legend>
                    <OptionCards
                        label="Extensions"
                        value={flavour === '' ? 'none' : flavour}
                        onChange={(value) => {
                            const next = value === 'none' ? '' : value;
                            const option = engine.flavours.find(
                                (item) => item.flavour === next,
                            );
                            const available =
                                option?.versions ?? engine.versions;
                            setFlavour(next);
                            setVersion((current) =>
                                available.includes(current)
                                    ? current
                                    : (available[0] ?? ''),
                            );
                        }}
                        options={[
                            {
                                value: 'none' as const,
                                title: 'None',
                                description: `Plain ${engine.label}. You can add extensions it ships with later.`,
                            },
                            ...engine.flavours.map((option) => ({
                                value: option.flavour,
                                title: option.label,
                                description:
                                    option.unavailable ??
                                    `${option.tagline}. Backups and restores work the same.`,
                                disabled: option.unavailable !== null,
                            })),
                        ]}
                    />
                </fieldset>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
                <Field
                    id="add-db-version"
                    label="Version"
                    error={errors.version ?? errors.source}
                >
                    <Select value={version} onValueChange={setVersion}>
                        <SelectTrigger id="add-db-version" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {versions.map((item) => (
                                <SelectItem key={item} value={item}>
                                    {engine?.label} {item}
                                    {item === recommended && (
                                        <span className="ml-2 text-muted-foreground">
                                            recommended
                                        </span>
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <Field
                    id="add-db-name"
                    label="Service name"
                    error={errors.name}
                >
                    <Input
                        id="add-db-name"
                        required
                        maxLength={63}
                        value={name}
                        onChange={(event) => {
                            setName(event.target.value);
                            setNameTouched(true);
                        }}
                    />
                </Field>
            </div>
            <StoragePicker
                kind="database"
                value={storage}
                onChange={setStorage}
                error={errors.storage}
            />
            <ConnectTo
                consumers={consumers}
                value={connectTo}
                onChange={setConnectTo}
                helper="The services you pick get its connection variables with the next deploy."
                errors={errors}
            />
            <p className="max-w-[60ch] type-small text-muted-foreground">
                Credentials are generated per environment and stored as secrets.
                {consumers.length > 0
                    ? ' You can connect more services on the canvas later.'
                    : ' Connect a service to it on the canvas to inject them.'}
            </p>
            <div className="flex justify-end">
                <Button
                    type="submit"
                    disabled={processing || !engine || name === ''}
                >
                    Add database
                </Button>
            </div>
        </form>
    );
}

/**
 * A worker or cron: the image of an app service with its own command. A cron
 * may also run the image of an image service (D152); its schedule is chosen
 * here and saved with it (D185).
 */
export function ProcessForm({
    kind,
    submit,
    processing,
    errors,
    parents,
    defaultParent = null,
}: FormProps & {
    kind: 'worker' | 'cron';
    parents: ProcessParent[];
    defaultParent?: string | null;
}) {
    const [parent, setParent] = useState(
        parents.find((item) => item.id === defaultParent)?.id ??
            parents[0]?.id ??
            '',
    );
    const [value, setValue] = useState(() => newProcess(kind));
    const chosen = parents.find((item) => item.id === parent);
    const complete = isProcessComplete(value);
    // Said while typing; what is only missing is said by the disabled button.
    const unclosed = parseArgv(value.command) === null;

    if (parents.length === 0) {
        return (
            <p className="max-w-[60ch] type-body text-muted-foreground">
                {kind === 'worker'
                    ? 'Workers run the image of an app built from a repository. Add a Git repository first.'
                    : 'A cron job runs the image of an app or image service with its own command. Add one first.'}
            </p>
        );
    }

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();

        if (!complete) {
            return;
        }

        submit({
            kind,
            name: value.name,
            parentServiceId: parent,
            startCommand: parseArgv(value.command),
            schedule:
                kind === 'cron' ? scheduleInput(value.schedule) : undefined,
        });
    };

    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <ProcessFields
                id="add-process"
                value={value}
                onChange={setValue}
                framework={chosen?.logo}
                image={chosen?.kind === 'image'}
                autoFocus
                errors={{
                    name: errors.name,
                    command: unclosed
                        ? processProblems(value).command
                        : errors.startCommand,
                    schedule: errors['schedule.cron'] ?? errors.schedule,
                }}
            >
                <Field
                    id="add-process-parent"
                    label={kind === 'worker' ? 'App' : 'Runs the image of'}
                    error={errors.parentServiceId}
                >
                    <Select value={parent} onValueChange={setParent}>
                        <SelectTrigger
                            id="add-process-parent"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {parents.map((item) => (
                                <SelectItem key={item.id} value={item.id}>
                                    {item.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
            </ProcessFields>
            <div className="flex flex-wrap items-center justify-end gap-3">
                {kind === 'cron' &&
                    value.command !== '' &&
                    value.schedule === undefined && (
                        <p className="type-small text-muted-foreground">
                            Choose when it runs.
                        </p>
                    )}
                <Button
                    type="submit"
                    disabled={processing || parent === '' || !complete}
                >
                    {kind === 'worker' ? 'Add worker' : 'Add cron job'}
                </Button>
            </div>
        </form>
    );
}
