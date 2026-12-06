import { router } from '@inertiajs/react';
import { FileUp, Info } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { Logo } from '@/components/logo';
import { Callout } from '@/components/patterns/callout';
import { LearnMore } from '@/components/patterns/learn-more';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import {
    BlueprintCanvas,
    resourcesLine,
} from '@/features/blueprints/blueprint-canvas';
import { NoteList } from '@/features/blueprints/note-list';
import { failureMessage } from '@/features/new-project/queries';
import { formatBytes, plural } from '@/lib/format';
import { MetaLine } from '@/components/patterns/meta-line';
import { store } from '@/routes/team-templates';
import { useTemplateCheck } from './team-template-queries';
import type { TemplateSource } from './team-template-queries';
import { TemplateImages } from './team-template-section';
import { TemplateFirewall } from './template-firewall';

type Check = App.Data.Templates.TemplateCheckData;

const sources: { value: TemplateSource; label: string }[] = [
    { value: 'upload', label: 'Upload' },
    { value: 'paste', label: 'Paste' },
    { value: 'url', label: 'From URL' },
];

/**
 * "Add your own template" (D136, docs/17 §3.6): a launchroom template file
 * by upload, paste or an https address, checked live by the same rules as
 * launchroom's templates. The preview shows the services it creates and the
 * images it runs; problems are listed line by line, and Save stays disabled
 * with the reason beside it until the file passes.
 */
export function AddTemplateSheet({
    open,
    onOpenChange,
    maxBytes,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    maxBytes: number;
}) {
    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            size="lg"
            title="Add your own template"
            description="A template file in launchroom’s format, from GitHub or your computer."
        >
            {open && (
                <AddTemplateForm
                    maxBytes={maxBytes}
                    onDone={() => onOpenChange(false)}
                />
            )}
        </SidePanel>
    );
}

export function AddTemplateForm({
    maxBytes,
    onDone,
    initial,
}: {
    maxBytes: number;
    onDone?: () => void;
    /** Design gallery: a fixed state instead of a live check. */
    initial?: { source: TemplateSource; text?: string; check?: Check | null };
}) {
    const [source, setSource] = useState<TemplateSource>(
        initial?.source ?? 'upload',
    );
    const [content, setContent] = useState(initial?.text ?? '');
    const [fileName, setFileName] = useState<string | null>(
        initial?.source === 'upload' && initial.text ? 'whoami.yaml' : null,
    );
    const [url, setUrl] = useState(
        initial?.source === 'url' ? (initial.text ?? '') : '',
    );
    const [fileFailure, setFileFailure] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [saveError, setSaveError] = useState<string | null>(null);
    const upload = useRef<HTMLInputElement>(null);

    const ready =
        initial?.check === undefined &&
        (source === 'url' ? url.trim() !== '' : content.trim() !== '');
    const payload = useMemo(
        () => ({
            source,
            content: source === 'url' ? null : content,
            url: source === 'url' ? url.trim() : null,
        }),
        [source, content, url],
    );
    const query = useTemplateCheck(payload, ready);
    const result: Check | null =
        initial?.check !== undefined
            ? initial.check
            : ready
              ? (query.data ?? null)
              : null;
    const loading = ready && (query.isFetching || !query.settled);
    const failure =
        fileFailure ??
        (ready
            ? failureMessage(query.error, 'The check didn’t finish. Try again.')
            : null);

    const refused =
        result?.notes.filter((note) => note.kind === 'refused') ?? [];
    const advice =
        result?.notes.filter((note) => note.kind !== 'refused') ?? [];
    const template = result?.template ?? null;
    const hasInput =
        source === 'url' ? url.trim() !== '' : content.trim() !== '';

    const reason = !hasInput
        ? source === 'url'
            ? 'Enter the file’s address first.'
            : source === 'upload'
              ? 'Choose a file first.'
              : 'Paste a template first.'
        : loading
          ? 'Checking the file.'
          : result?.error
            ? 'The file couldn’t be read.'
            : template === null
              ? 'Fix the problems above first.'
              : null;

    const read = (file: File | undefined) => {
        if (!file) {
            return;
        }

        if (file.size > maxBytes) {
            setFileFailure(
                `${file.name} is larger than ${formatBytes(maxBytes)}.`,
            );

            return;
        }

        setFileFailure(null);
        void file.text().then((text) => {
            setContent(text);
            setFileName(file.name);
        });
    };

    const save = () => {
        setSaving(true);
        setSaveError(null);
        router.post(store().url, payload, {
            preserveScroll: true,
            onSuccess: () => onDone?.(),
            onError: (errors) =>
                setSaveError(
                    Object.values(errors)[0] ?? 'The template wasn’t saved.',
                ),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <>
            <SheetSection>
                <div className="flex flex-col gap-4">
                    <Tabs
                        value={source}
                        onValueChange={(next) =>
                            setSource(next as TemplateSource)
                        }
                    >
                        <TabsList aria-label="Where the template is">
                            {sources.map((option) => (
                                <TabsTrigger
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>

                    {source === 'upload' && (
                        <div
                            className="flex flex-col items-center gap-3 rounded-xl border border-dashed bg-recessed px-4 py-8 text-center"
                            onDragOver={(event) => event.preventDefault()}
                            onDrop={(event) => {
                                event.preventDefault();
                                read(event.dataTransfer.files[0]);
                            }}
                        >
                            <FileUp
                                aria-hidden="true"
                                className="size-5 text-muted-foreground"
                            />
                            {fileName && content !== '' ? (
                                <span className="flex flex-col gap-0.5">
                                    <span className="type-mono">
                                        {fileName}
                                    </span>
                                    <span className="type-small text-muted-foreground">
                                        {formatBytes(new Blob([content]).size)}
                                    </span>
                                </span>
                            ) : (
                                <span className="type-body text-muted-foreground">
                                    Drop a .yaml file here
                                </span>
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => upload.current?.click()}
                            >
                                {fileName
                                    ? 'Choose another file'
                                    : 'Choose a file'}
                            </Button>
                            <input
                                ref={upload}
                                type="file"
                                accept=".yml,.yaml,text/yaml"
                                className="hidden"
                                aria-label="Template file"
                                onChange={(event) =>
                                    read(event.target.files?.[0])
                                }
                            />
                        </div>
                    )}

                    {source === 'paste' && (
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="template-yaml">Template</Label>
                            <Textarea
                                id="template-yaml"
                                value={content}
                                onChange={(event) => {
                                    setContent(event.target.value);
                                    setFileName(null);
                                }}
                                spellCheck={false}
                                placeholder={
                                    'schema: launchroom.template/v1\nid: my-app\nname: My app\n…'
                                }
                                className="[field-sizing:fixed] max-h-[420px] min-h-56 overflow-y-auto font-mono text-[13px] leading-5"
                            />
                        </div>
                    )}

                    {source === 'url' && (
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="template-url">File address</Label>
                            <Input
                                id="template-url"
                                value={url}
                                onChange={(event) => setUrl(event.target.value)}
                                spellCheck={false}
                                inputMode="url"
                                placeholder="https://raw.githubusercontent.com/you/templates/main/app.yaml"
                                className="font-mono"
                            />
                            <p className="type-small text-muted-foreground">
                                A raw GitHub file or gist. Check for updates
                                reads it again later.
                            </p>
                        </div>
                    )}

                    <LearnMore page="projects/write-your-own-template">
                        How to write a template
                    </LearnMore>
                </div>
            </SheetSection>

            {(loading || failure || result) && (
                <SheetSection
                    title={template ? 'What it creates' : undefined}
                    control={loading ? <Spinner /> : undefined}
                >
                    <div className="flex flex-col gap-4">
                        {failure && <Callout tone="error" title={failure} />}
                        {result?.error && (
                            <Callout tone="error" title={result.error} />
                        )}
                        {!result && loading && (
                            <p className="type-small text-muted-foreground">
                                Checking the file…
                            </p>
                        )}

                        {refused.length > 0 && (
                            <div className="flex flex-col gap-3 rounded-xl border p-4">
                                <span className="type-label">
                                    {plural(refused.length, 'problem')} to fix
                                </span>
                                <NoteList notes={refused} />
                            </div>
                        )}

                        {template && (
                            <>
                                <div className="flex items-center gap-3">
                                    <Logo
                                        kind={template.logo}
                                        name={template.name}
                                        size={32}
                                        decorative
                                    />
                                    <span className="flex min-w-0 flex-col">
                                        <span className="truncate type-heading">
                                            {template.name}
                                        </span>
                                        <MetaLine className="type-small text-muted-foreground">
                                            {plural(
                                                template.preview.services
                                                    .length,
                                                'service',
                                            )}
                                            {resourcesLine(template.preview)}
                                        </MetaLine>
                                    </span>
                                </div>
                                <BlueprintCanvas preview={template.preview} />
                                <TemplateFirewall
                                    services={template.preview.services}
                                    team
                                />
                                {result && result.images.length > 0 && (
                                    <div className="flex flex-col gap-2">
                                        <span className="type-label">
                                            Images it runs
                                        </span>
                                        <TemplateImages
                                            images={result.images}
                                        />
                                    </div>
                                )}
                            </>
                        )}

                        {advice.length > 0 && <NoteList notes={advice} />}

                        {result?.replaces && (
                            <p className="flex items-start gap-2 type-small text-muted-foreground">
                                <Info
                                    aria-hidden="true"
                                    className="mt-0.5 size-3.5 shrink-0"
                                />
                                <span>
                                    Your team already has a template with the id{' '}
                                    <code className="type-mono-small text-foreground">
                                        {result.slug}
                                    </code>
                                    . Saving replaces {result.replaces}.
                                </span>
                            </p>
                        )}
                    </div>
                </SheetSection>
            )}

            <SheetSection className="sticky -bottom-16 z-10 mt-auto border-t bg-card">
                <div className="flex flex-col gap-2">
                    {saveError && (
                        <p className="type-small text-status-error">
                            {saveError}
                        </p>
                    )}
                    <ReasonHint reason={reason} align="end">
                        <Button
                            onClick={save}
                            disabled={saving || reason !== null}
                        >
                            {saving && <Spinner />}
                            {result?.replaces
                                ? `Replace ${result.replaces}`
                                : 'Add to your templates'}
                        </Button>
                    </ReasonHint>
                </div>
            </SheetSection>
        </>
    );
}
