import { Pencil, RotateCcw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * Detected + Override for a port (design-system §6, U27): the detected
 * port in mono with where it came from and **Change**; changing it shows
 * the field with "Use 3000" to go back. `value` null means the detected
 * port is used.
 */
export function DetectedPort({
    id,
    detected,
    source,
    value,
    onChange,
    error,
}: {
    id: string;
    detected: number;
    /** "Detected", "Detected from the image". */
    source: string;
    value: string | null;
    onChange: (value: string | null) => void;
    error?: string;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-1.5">
            <Label htmlFor={id}>Port</Label>
            {value === null ? (
                <div className="flex h-9 items-center gap-2.5">
                    <span className="type-mono text-foreground">
                        {detected}
                    </span>
                    <span className="truncate type-small text-muted-foreground">
                        {source}
                    </span>
                    <Button
                        id={id}
                        variant="ghost"
                        size="sm"
                        className="ml-auto h-8 px-2"
                        aria-label={`Change port ${detected}`}
                        onClick={() => onChange(String(detected))}
                    >
                        <Pencil aria-hidden="true" />
                        Change
                    </Button>
                </div>
            ) : (
                <div className="flex items-center gap-2">
                    <Input
                        id={id}
                        inputMode="numeric"
                        autoFocus
                        value={value}
                        aria-invalid={error ? true : undefined}
                        onChange={(event) =>
                            onChange(event.target.value.replace(/\D/g, ''))
                        }
                        className="w-24 font-mono tabular-nums"
                    />
                    <Button
                        variant="ghost"
                        size="sm"
                        className="h-8 px-2"
                        onClick={() => onChange(null)}
                    >
                        <RotateCcw aria-hidden="true" />
                        Use {detected}
                    </Button>
                </div>
            )}
            {error && <p className="type-small text-status-error">{error}</p>}
        </div>
    );
}
