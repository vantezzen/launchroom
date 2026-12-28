import { Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { EnvNote } from './env-file';

/** Larger files aren't a `.env`. */
const MAX_BYTES = 256 * 1024;

/**
 * The dialog that takes a `.env`, pasted or as a file: contents, problems by
 * line, then what the caller shows about the found keys. Saved variables
 * read it on the server (ImportDialog), New project in the page.
 */
export function PasteEnvDialog({
    open,
    onOpenChange,
    title,
    description,
    content,
    onContent,
    errors,
    warnings,
    error,
    submitLabel,
    disabled,
    busy = false,
    onSubmit,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: ReactNode;
    content: string;
    onContent: (content: string) => void;
    errors: EnvNote[];
    warnings: EnvNote[];
    error?: string | null;
    submitLabel: string;
    disabled: boolean;
    busy?: boolean;
    onSubmit: () => void;
    /** What adding the found keys does. */
    children?: ReactNode;
}) {
    const file = useRef<HTMLInputElement>(null);
    const [fileError, setFileError] = useState<string | null>(null);

    const read = async (picked: File) => {
        if (picked.size > MAX_BYTES) {
            setFileError(`${picked.name} is too large for a .env file.`);

            return;
        }

        try {
            onContent(await picked.text());
            setFileError(null);
        } catch {
            setFileError(`${picked.name} couldn’t be read.`);
        }
    };

    const problem = fileError ?? error;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-2xl">
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{description}</DialogDescription>
                <form
                    className="flex min-w-0 flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        // The dialog is a portal: a form around the page's button would submit too.
                        event.stopPropagation();

                        if (!disabled && !busy) {
                            onSubmit();
                        }
                    }}
                >
                    <div className="flex flex-col gap-2">
                        <div className="flex items-center justify-between gap-3">
                            <Label htmlFor="import-content">
                                File contents
                            </Label>
                            <input
                                ref={file}
                                type="file"
                                className="hidden"
                                aria-hidden="true"
                                tabIndex={-1}
                                onChange={(event) => {
                                    const picked = event.target.files?.[0];
                                    event.target.value = '';

                                    if (picked) {
                                        void read(picked);
                                    }
                                }}
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => file.current?.click()}
                            >
                                <Upload aria-hidden="true" />
                                Upload a file
                            </Button>
                        </div>
                        <textarea
                            id="import-content"
                            value={content}
                            onChange={(event) => onContent(event.target.value)}
                            rows={8}
                            autoFocus
                            spellCheck={false}
                            autoComplete="off"
                            placeholder={
                                'DATABASE_URL=postgres://…\nSTRIPE_SECRET_KEY=sk_live_…'
                            }
                            className="w-full resize-y rounded-md border border-input bg-transparent px-3 py-2 type-mono-small shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        />
                    </div>

                    {errors.length > 0 && (
                        <ul
                            role="alert"
                            className="flex flex-col gap-1 type-small text-status-error"
                        >
                            {errors.map((item) => (
                                <li key={`${item.line}-${item.message}`}>
                                    Line {item.line}: {item.message}
                                </li>
                            ))}
                        </ul>
                    )}

                    {children}

                    {warnings.length > 0 && (
                        <ul className="flex flex-col gap-1 type-small text-muted-foreground">
                            {warnings.map((item) => (
                                <li key={`${item.line}-${item.message}`}>
                                    Line {item.line}: {item.message}
                                </li>
                            ))}
                        </ul>
                    )}

                    {problem && (
                        <p role="alert" className="type-body text-status-error">
                            {problem}
                        </p>
                    )}

                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={disabled || busy}>
                            {busy && <Spinner />}
                            {submitLabel}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
