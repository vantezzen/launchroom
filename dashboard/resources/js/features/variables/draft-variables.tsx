import {
    ArrowDownToLine,
    Braces,
    ClipboardPaste,
    Globe,
    Link2,
    Plus,
    Sparkles,
    X,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { preferFor, removeDraftValue, setDraftValue, undoPaste } from './draft';
import type { DraftRow, VariablesDraft } from './draft';
import { parseEnvFile } from './env-file';
import type { EnvEntry } from './env-file';
import { PasteEnvDialog } from './paste-env-dialog';
import { isBrowserInlined, suggestSecret } from './secrets';
import {
    KeyField,
    SecretField,
    ValueField,
    keyInvalid,
} from './variable-fields';
import { VariableInput, VariableLine } from './variable-input';
import { VariableTag } from './variable-tag';

type Scope = App.Data.Variables.ReferenceScopeData;

/** Unset keys shown before "Show N more". */
const SHOWN = 5;

/** "Paste .env" and "Add", in a section's heading or an empty row. */
export function DraftVariableActions({
    onPaste,
    onAdd,
}: {
    onPaste: () => void;
    onAdd: () => void;
}) {
    return (
        <span className="flex shrink-0 items-center gap-2">
            <Button type="button" variant="outline" size="sm" onClick={onPaste}>
                <ClipboardPaste aria-hidden="true" />
                Paste .env
            </Button>
            <Button type="button" variant="outline" size="sm" onClick={onAdd}>
                <Plus aria-hidden="true" />
                Add
            </Button>
        </span>
    );
}

/**
 * The variables of a service that isn't created yet, on the same rows,
 * fields and dialogs as saved ones (docs/08 §13.1).
 */
export function DraftVariables({
    id,
    rows,
    draft,
    onChange,
    logos = {},
    errors = {},
    empty,
    actions,
    className,
}: {
    /** Prefix of the field ids. */
    id: string;
    rows: DraftRow[];
    draft: VariablesDraft;
    onChange: (draft: VariablesDraft) => void;
    /** Marks of outside services by key (Stripe for STRIPE_SECRET_KEY). */
    logos?: Record<string, string>;
    /** Messages of a rejected form by key. */
    errors?: Record<string, string>;
    empty: string;
    actions?: ReactNode;
    className?: string;
}) {
    const [all, setAll] = useState(false);
    const pasted = draft.undo === null ? 0 : Object.keys(draft.undo).length;

    let unset = 0;
    const isExtra = (row: DraftRow) =>
        row.kind === 'value' &&
        !row.required &&
        !row.added &&
        draft.values[row.key] === undefined &&
        ++unset > SHOWN;
    const extra = rows.filter(isExtra);
    // One hidden row takes the space of the button that shows it.
    const shown =
        all || extra.length <= 1
            ? rows
            : rows.filter((row) => !extra.includes(row));

    if (rows.length === 0) {
        return (
            <div
                className={cn(
                    'flex flex-wrap items-center gap-3.5 px-4 py-3.5',
                    className,
                )}
            >
                <span
                    aria-hidden="true"
                    className="flex size-8 shrink-0 items-center justify-center rounded-[9px] border bg-card text-muted-foreground"
                >
                    <Braces className="size-4" />
                </span>
                <span className="min-w-0 flex-1 type-label">{empty}</span>
                {actions}
            </div>
        );
    }

    return (
        <div className={cn('@container flex flex-col', className)}>
            {pasted > 0 && (
                <p
                    role="status"
                    className="flex items-center gap-2 border-b bg-recessed px-4 py-2 type-small text-foreground"
                >
                    <ClipboardPaste
                        aria-hidden="true"
                        className="size-3.5 shrink-0 text-muted-foreground"
                    />
                    <span className="flex-1">
                        {plural(pasted, 'variable')} from the pasted .env
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="h-7 px-2"
                        onClick={() => onChange(undoPaste(draft))}
                    >
                        Undo
                    </Button>
                </p>
            )}
            <ul aria-label="Variables" className="divide-y">
                {shown.map((row) => (
                    <li key={row.key} className="px-4 py-2">
                        <Row
                            id={`${id}-${row.key}`}
                            row={row}
                            draft={draft}
                            onChange={onChange}
                            logo={logos[row.key]}
                            error={errors[row.key]}
                        />
                    </li>
                ))}
            </ul>
            {shown.length < rows.length && (
                <button
                    type="button"
                    onClick={() => setAll(true)}
                    className="border-t px-4 py-2.5 text-left type-label text-muted-foreground hover:bg-hover hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                >
                    Show {rows.length - shown.length} more
                </button>
            )}
        </div>
    );
}

function Row({
    id,
    row,
    draft,
    onChange,
    logo,
    error,
}: {
    id: string;
    row: DraftRow;
    draft: VariablesDraft;
    onChange: (draft: VariablesDraft) => void;
    logo?: string;
    error?: string;
}) {
    const media = (
        <span className="hidden size-5 shrink-0 @lg:block" aria-hidden="true">
            {logo && <Logo kind={logo} size={20} decorative />}
        </span>
    );
    const quiet =
        'text-muted-foreground underline decoration-border-strong underline-offset-4 hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none rounded-sm type-small';

    if (row.kind === 'database') {
        const more = row.keys.length - 1;

        return (
            <VariableLine
                name={row.key}
                media={media}
                tag={
                    more > 0 && (
                        <span
                            title={row.keys.join(', ')}
                            className="shrink-0 type-small text-muted-foreground"
                        >
                            and {more} more
                        </span>
                    )
                }
                note={
                    row.unused?.host &&
                    `The pasted value points to ${row.unused.host}, which the server can’t reach.`
                }
                actions={
                    row.unused && (
                        <button
                            type="button"
                            className={quiet}
                            onClick={() =>
                                onChange(preferFor(draft, row.engine, 'own'))
                            }
                        >
                            {more > 0
                                ? 'Keep pasted values'
                                : 'Keep pasted value'}
                        </button>
                    )
                }
            >
                <span className="flex min-h-6 items-center">
                    <VariableTag
                        icon={Link2}
                        label={`From ${row.label}`}
                        title={`The connection to ${row.label} sets ${row.keys.join(', ')}.`}
                    />
                </span>
            </VariableLine>
        );
    }

    if (row.kind === 'generated') {
        return (
            <VariableLine name={row.key} media={media}>
                <span className="flex min-h-6 items-center">
                    <VariableTag
                        icon={Sparkles}
                        label="Generated"
                        title="launchroom creates a random value on the first deploy and keeps it."
                    />
                </span>
            </VariableLine>
        );
    }

    if (row.kind === 'address') {
        return (
            <VariableLine
                name={row.key}
                media={media}
                actions={
                    <button
                        type="button"
                        className={quiet}
                        onClick={() =>
                            onChange(
                                setDraftValue(draft, row.key, {
                                    value: '',
                                    secret: false,
                                }),
                            )
                        }
                    >
                        Set a value
                    </button>
                }
            >
                <span className="flex min-h-6 items-center">
                    <VariableTag
                        icon={Globe}
                        label={`Address of ${row.service}`}
                        title={`Uses ${row.value}, the public address of ${row.service}.`}
                    />
                </span>
            </VariableLine>
        );
    }

    const secret = draft.values[row.key]?.secret ?? suggestSecret(row.key);
    const noteId = `${id}-note`;

    return (
        <VariableLine
            name={row.key}
            htmlFor={id}
            media={media}
            note={
                error ? (
                    <span id={noteId} className="text-status-error">
                        {error}
                    </span>
                ) : (
                    row.reason && <span id={noteId}>{row.reason}</span>
                )
            }
            actions={
                row.replaces ? (
                    <button
                        type="button"
                        className={quiet}
                        onClick={() =>
                            onChange(
                                preferFor(
                                    draft,
                                    row.replaces?.engine ?? '',
                                    'database',
                                ),
                            )
                        }
                    >
                        Use {row.replaces.label}
                    </button>
                ) : (
                    row.added && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Remove ${row.key}`}
                            onClick={() =>
                                onChange(removeDraftValue(draft, row.key))
                            }
                        >
                            <X aria-hidden="true" />
                        </Button>
                    )
                )
            }
        >
            <VariableInput
                id={id}
                name={row.key}
                value={row.value}
                secret={secret}
                placeholder={
                    row.required ? 'Needed for the first deploy' : 'Not set'
                }
                invalid={error !== undefined}
                describedBy={error || row.reason ? noteId : undefined}
                onChange={(value) =>
                    onChange(setDraftValue(draft, row.key, { value, secret }))
                }
            />
        </VariableLine>
    );
}

/** Adds one variable to a draft, with the fields of the saved variable dialog. */
export function DraftVariableDialog({
    open,
    onOpenChange,
    draft,
    scopes,
    onAdd,
    onPasteEnv,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    draft: VariablesDraft;
    scopes: Scope[];
    onAdd: (key: string, value: string, secret: boolean) => void;
    onPasteEnv: (text: string) => void;
    /** The app it belongs to, with several on the page. */
    children?: ReactNode;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogTitle>Add variable</DialogTitle>
                <DialogDescription className="sr-only">
                    It is saved when the project is created.
                </DialogDescription>
                <DraftVariableForm
                    draft={draft}
                    scopes={scopes}
                    onPasteEnv={onPasteEnv}
                    onAdd={(key, value, secret) => {
                        onAdd(key, value, secret);
                        onOpenChange(false);
                    }}
                >
                    {children}
                </DraftVariableForm>
            </DialogContent>
        </Dialog>
    );
}

function DraftVariableForm({
    draft,
    scopes,
    onAdd,
    onPasteEnv,
    children,
}: {
    draft: VariablesDraft;
    scopes: Scope[];
    onAdd: (key: string, value: string, secret: boolean) => void;
    onPasteEnv: (text: string) => void;
    children?: ReactNode;
}) {
    const [key, setKey] = useState('');
    const [value, setValue] = useState('');
    const [picked, setPicked] = useState<boolean | null>(null);
    const inlined = isBrowserInlined(key);
    const secret = !inlined && (picked ?? suggestSecret(key));

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                event.stopPropagation();

                if (key !== '' && !keyInvalid(key)) {
                    onAdd(key, value, secret);
                }
            }}
        >
            {children}
            <KeyField
                value={key}
                onChange={setKey}
                autoFocus
                onPasteEnv={onPasteEnv}
                helper={
                    (draft.values[key]?.value ?? '') !== ''
                        ? 'Replaces the value entered before.'
                        : 'Paste a whole .env file here to import it.'
                }
            />
            <ValueField value={value} onChange={setValue} scopes={scopes} />
            <SecretField
                name={key}
                inlined={inlined}
                checked={secret}
                onChange={setPicked}
            />
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button type="submit" disabled={key === '' || keyInvalid(key)}>
                    Add variable
                </Button>
            </DialogFooter>
        </form>
    );
}

/** Reads a pasted `.env` in the page; nothing is sent before the project is created. */
export function DraftPasteDialog({
    text,
    onTextChange,
    draft,
    onPaste,
    children,
}: {
    /** null: closed. */
    text: string | null;
    onTextChange: (text: string | null) => void;
    draft: VariablesDraft;
    onPaste: (entries: EnvEntry[]) => void;
    children?: ReactNode;
}) {
    const { entries, errors, warnings } = parseEnvFile(text ?? '');
    const replaced = entries.filter(
        ({ key }) => (draft.values[key]?.value ?? '') !== '',
    ).length;

    return (
        <PasteEnvDialog
            open={text !== null}
            onOpenChange={(open) => onTextChange(open ? '' : null)}
            title="Paste .env"
            description="The values stay on this page until you create the project."
            content={text ?? ''}
            onContent={onTextChange}
            errors={errors}
            warnings={warnings}
            submitLabel={
                entries.length === 0
                    ? 'Add variables'
                    : `Add ${plural(entries.length, 'variable')}`
            }
            disabled={entries.length === 0 || errors.length > 0}
            onSubmit={() => {
                onPaste(entries);
                onTextChange(null);
            }}
        >
            {children}
            {replaced > 0 && (
                <p className="flex items-center gap-2 type-small text-muted-foreground">
                    <ArrowDownToLine
                        aria-hidden="true"
                        className="size-3.5 shrink-0"
                    />
                    {replaced === 1
                        ? '1 value entered before is replaced.'
                        : `${replaced} values entered before are replaced.`}
                </p>
            )}
        </PasteEnvDialog>
    );
}
