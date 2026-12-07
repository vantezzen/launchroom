import { Globe, Lock, Plus, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';

export type BucketRow = { name: string; public: boolean };

/** At most this many buckets per service (BucketSource::MAX_BUCKETS). */
export const MAX_BUCKETS = 16;

/** S3 bucket names: 3 to 63 lowercase letters, digits, dots and hyphens. */
export function bucketNameError(name: string): string | null {
    if (name === '') {
        return 'Enter a name.';
    }

    if (!/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/.test(name)) {
        return 'Use 3 to 63 lowercase letters, digits, dots and hyphens.';
    }

    return null;
}

/**
 * The buckets of a Bucket service (D144): a name each and whether anyone
 * may read its files by URL. Private by default; public allows reading
 * single files, never listing, uploading or deleting.
 */
export function BucketList({
    value,
    onChange,
    errors = {},
    disabled = false,
    idPrefix,
}: {
    value: BucketRow[];
    onChange: (next: BucketRow[]) => void;
    /** Server errors keyed like `buckets.0.name`. */
    errors?: Record<string, string>;
    disabled?: boolean;
    idPrefix: string;
}) {
    const names = value.map((row) => row.name);
    const update = (index: number, patch: Partial<BucketRow>) =>
        onChange(
            value.map((row, i) => (i === index ? { ...row, ...patch } : row)),
        );

    return (
        <div className="flex flex-col gap-2">
            <ul className="flex flex-col gap-2" aria-label="Buckets">
                {value.map((row, index) => {
                    const id = `${idPrefix}-${index}`;
                    const duplicate =
                        row.name !== '' && names.indexOf(row.name) !== index;
                    const error =
                        errors[`buckets.${index}.name`] ??
                        (row.name === ''
                            ? null
                            : duplicate
                              ? 'Each bucket needs its own name.'
                              : bucketNameError(row.name));

                    return (
                        <li
                            key={index}
                            className="flex flex-col gap-1 rounded-lg border bg-card p-2.5"
                        >
                            <div className="flex items-center gap-3">
                                <Input
                                    id={id}
                                    aria-label={`Bucket ${index + 1} name`}
                                    value={row.name}
                                    disabled={disabled}
                                    spellCheck={false}
                                    placeholder="uploads"
                                    className="font-mono text-[13px]"
                                    onChange={(event) =>
                                        update(index, {
                                            name: event.target.value
                                                .toLowerCase()
                                                .replace(/\s+/g, '-'),
                                        })
                                    }
                                />
                                <label
                                    htmlFor={`${id}-public`}
                                    className="flex shrink-0 items-center gap-2 type-small text-muted-foreground"
                                >
                                    {row.public ? (
                                        <Globe
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                    ) : (
                                        <Lock
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                    )}
                                    {row.public ? 'Public files' : 'Private'}
                                    <Switch
                                        id={`${id}-public`}
                                        checked={row.public}
                                        disabled={disabled}
                                        onCheckedChange={(checked) =>
                                            update(index, { public: checked })
                                        }
                                    />
                                </label>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label={`Remove bucket ${row.name || index + 1}`}
                                    disabled={disabled || value.length === 1}
                                    onClick={() =>
                                        onChange(
                                            value.filter((_, i) => i !== index),
                                        )
                                    }
                                >
                                    <X />
                                </Button>
                            </div>
                            {error && (
                                <p className="type-small text-status-error">
                                    {error}
                                </p>
                            )}
                        </li>
                    );
                })}
            </ul>
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={disabled || value.length >= MAX_BUCKETS}
                    onClick={() =>
                        onChange([...value, { name: '', public: false }])
                    }
                >
                    <Plus />
                    Add bucket
                </Button>
            </div>
            {errors.buckets && (
                <p className="type-small text-status-error">{errors.buckets}</p>
            )}
            <p className="max-w-[60ch] type-small text-muted-foreground">
                Public files can be read by anyone who has their URL, once the
                service has a domain. Nobody can list, upload or delete without
                the keys.
            </p>
        </div>
    );
}

/** Whether every row has a valid, unique name. */
export function bucketsValid(rows: BucketRow[]): boolean {
    const names = rows.map((row) => row.name);

    return (
        rows.length > 0 &&
        rows.every((row) => bucketNameError(row.name) === null) &&
        new Set(names).size === names.length
    );
}
