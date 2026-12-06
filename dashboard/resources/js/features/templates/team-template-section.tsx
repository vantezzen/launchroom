import { router } from '@inertiajs/react';
import {
    ArrowUpRight,
    Check,
    FileText,
    Link2,
    Minus,
    Pin,
    Plus,
    RefreshCw,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { SheetSection } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { NoteList } from '@/features/blueprints/note-list';
import { relativeTime } from '@/lib/format';
import { requestJson, RequestFailed } from '@/lib/http';
import { cn } from '@/lib/utils';
import {
    checkUpdate,
    destroy,
    update as applyUpdate,
} from '@/routes/team-templates';

type Facts = App.Data.Templates.TeamTemplateFactsData;
type Image = App.Data.Templates.TemplateImageData;
type Update = App.Data.Templates.TemplateUpdateData;
type Change = App.Data.Templates.TemplateChangeData;

/** The file's name in its address: ".../main/guestbook.yaml" → "guestbook.yaml". */
export function fileName(url: string): string {
    const path = url.replace(/[?#].*$/, '').replace(/\/+$/, '');

    return decodeURIComponent(path.slice(path.lastIndexOf('/') + 1)) || url;
}

/**
 * The images a team's template runs (D136), before anything is created:
 * its author picked them, so they are listed with the service that runs
 * them. A pin marks an image pinned by digest.
 */
export function TemplateImages({ images }: { images: Image[] }) {
    if (images.length === 0) {
        return null;
    }

    return (
        <ul
            aria-label="Images"
            className="flex flex-col divide-y rounded-xl border"
        >
            {images.map((image) => (
                <li
                    key={`${image.service}-${image.image}`}
                    className="flex min-w-0 items-center gap-3 px-3 py-2"
                >
                    <span className="w-28 shrink-0 truncate type-small text-muted-foreground">
                        {image.service}
                    </span>
                    <code
                        className="min-w-0 flex-1 truncate type-mono-small"
                        title={image.image}
                    >
                        {image.image.replace(
                            /@sha256:([0-9a-f]{8})[0-9a-f]{56}$/,
                            '@sha256:$1…',
                        )}
                    </code>
                    {image.pinned && (
                        <span className="flex shrink-0 items-center gap-1 type-small text-muted-foreground">
                            <Pin aria-hidden="true" className="size-3" />
                            Pinned
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}

const changeLook: Record<Change['kind'], { icon: typeof Plus; label: string }> =
    {
        added: { icon: Plus, label: 'Added' },
        removed: { icon: Minus, label: 'Removed' },
        changed: { icon: RefreshCw, label: 'Changed' },
    };

function ChangeList({ changes }: { changes: Change[] }) {
    return (
        <ul className="flex flex-col gap-1.5">
            {changes.map((change, index) => {
                const { icon: Icon, label } = changeLook[change.kind];

                return (
                    <li
                        key={`${change.subject}-${index}`}
                        className="flex items-start gap-2.5 type-small"
                    >
                        <Icon
                            aria-label={label}
                            className="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                        />
                        <span className="min-w-0 flex-1">
                            {change.subject}
                            {change.detail && (
                                <span className="block truncate type-mono-small text-muted-foreground">
                                    {change.detail}
                                </span>
                            )}
                        </span>
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * Where a team's template came from and what can be done with it (D136):
 * the file or address it was added from, when it was read, and for owners
 * and admins Check for updates (URL templates; shows what changes, applies
 * nothing until Update) and Remove.
 */
export function TeamTemplateSection({
    facts,
    name,
    canManage,
    onRemoved,
    initialResult = null,
}: {
    facts: Facts;
    name: string;
    canManage: boolean;
    onRemoved?: () => void;
    /** Design gallery: a check that already ran. */
    initialResult?: Update | null;
}) {
    const [checking, setChecking] = useState(false);
    const [result, setResult] = useState<Update | null>(initialResult);
    const [failure, setFailure] = useState<string | null>(null);
    const [applying, setApplying] = useState(false);
    const [applyError, setApplyError] = useState<string | null>(null);

    const isUrl = facts.source === 'url' && facts.sourceUrl !== null;
    const when = isUrl ? facts.fetchedAt : facts.updatedAt;

    const runCheck = () => {
        setChecking(true);
        setFailure(null);
        setApplyError(null);
        requestJson<Update>('post', checkUpdate(facts.publicId).url)
            .then(setResult)
            .catch((cause: unknown) =>
                setFailure(
                    cause instanceof RequestFailed
                        ? cause.message
                        : 'The check didn’t finish. Try again.',
                ),
            )
            .finally(() => setChecking(false));
    };

    const apply = () => {
        if (!result?.sha256) {
            return;
        }

        setApplying(true);
        router.put(
            applyUpdate(facts.publicId).url,
            { sha256: result.sha256 },
            {
                preserveScroll: true,
                onSuccess: () => setResult(null),
                onError: (errors) =>
                    setApplyError(
                        Object.values(errors)[0] ??
                            'The update didn’t apply. Check again.',
                    ),
                onFinish: () => setApplying(false),
            },
        );
    };

    const blocking =
        result?.check?.notes.filter((note) => note.kind === 'refused') ?? [];

    return (
        <SheetSection>
            <div className="flex flex-col gap-3">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex min-w-0 items-start gap-2.5">
                        <span className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-md bg-recessed text-muted-foreground">
                            {isUrl ? (
                                <Link2
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            ) : (
                                <FileText
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            )}
                        </span>
                        <span className="flex min-w-0 flex-col">
                            <span className="type-label">
                                Added by your team
                            </span>
                            <span className="min-w-0 truncate type-small text-muted-foreground">
                                {isUrl && facts.sourceUrl ? (
                                    <a
                                        href={facts.sourceUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex max-w-full items-center gap-0.5 underline-offset-2 hover:text-foreground hover:underline"
                                        title={facts.sourceUrl}
                                    >
                                        <span className="truncate">
                                            {fileName(facts.sourceUrl)}
                                        </span>
                                        <ArrowUpRight
                                            aria-hidden="true"
                                            className="size-3 shrink-0"
                                        />
                                    </a>
                                ) : (
                                    `${facts.source === 'upload' ? 'Uploaded' : 'Pasted'}${when ? ` ${relativeTime(when)}` : ''}`
                                )}
                            </span>
                            {isUrl && when && (
                                <span className="type-small text-muted-foreground">
                                    Read {relativeTime(when)}
                                </span>
                            )}
                        </span>
                    </div>
                    {canManage && (
                        <div className="flex shrink-0 gap-2">
                            {isUrl && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={runCheck}
                                    disabled={checking}
                                >
                                    {checking ? <Spinner /> : <RefreshCw />}
                                    Check for updates
                                </Button>
                            )}
                            <ConfirmPopover
                                title={`Remove ${name}?`}
                                consequence="It leaves your templates. Projects created from it keep running."
                                confirmLabel="Remove"
                                tone="destructive"
                                onConfirm={() =>
                                    new Promise<void>((resolve) =>
                                        router.delete(
                                            destroy(facts.publicId).url,
                                            {
                                                preserveScroll: true,
                                                onSuccess: () => onRemoved?.(),
                                                onFinish: () => resolve(),
                                            },
                                        ),
                                    )
                                }
                            >
                                <Button variant="ghost" size="sm">
                                    <Trash2 />
                                    Remove
                                </Button>
                            </ConfirmPopover>
                        </div>
                    )}
                </div>

                {failure && <Callout tone="error" title={failure} />}
                {result?.error && <Callout tone="error" title={result.error} />}
                {result && !result.error && !result.changed && (
                    <p className="flex items-center gap-2 type-small text-muted-foreground">
                        <Check aria-hidden="true" className="size-3.5" />
                        No changes. This is the file at its address now.
                    </p>
                )}
                {result?.changed && (
                    <div
                        className={cn(
                            'flex flex-col gap-3 rounded-xl border p-4',
                        )}
                    >
                        <span className="type-label">
                            The file at its address changed
                        </span>
                        {result.changes.length > 0 ? (
                            <ChangeList changes={result.changes} />
                        ) : (
                            <p className="type-small text-muted-foreground">
                                Only comments or formatting changed.
                            </p>
                        )}
                        {blocking.length > 0 && (
                            <div className="flex flex-col gap-2 border-t pt-3">
                                <span className="type-small text-muted-foreground">
                                    The new version can’t be used yet:
                                </span>
                                <NoteList notes={blocking} />
                            </div>
                        )}
                        {applyError && (
                            <p className="type-small text-status-error">
                                {applyError}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={apply}
                                disabled={applying || blocking.length > 0}
                            >
                                {applying && <Spinner />}
                                Update template
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setResult(null)}
                            >
                                Keep this version
                            </Button>
                        </div>
                    </div>
                )}
            </div>
        </SheetSection>
    );
}
