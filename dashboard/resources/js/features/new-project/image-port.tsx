import { useState } from 'react';
import { OptionCards } from '@/components/patterns/option-cards';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useSettled } from '@/hooks/use-settled';
import { validPort } from '@/lib/port';
import { DetectedPort } from './detected-port';
import { parseImageReference } from './image-reference';
import { useImageInspection } from './queries';

type Inspection = App.Data.Projects.ImageInspectionData;
type PortChoice = 'web' | 'background';

/**
 * What the registry says about a typed image and the port that follows from
 * it. The Add sheet on the canvas and New project share this and
 * {@link PortField}. `port` is undefined while undecided, null for a
 * background process without an address.
 */
export function useImagePort(draft: string, project?: string) {
    const settled = useSettled(draft.trim());
    const parsed = parseImageReference(settled);
    const query = useImageInspection(parsed ? settled : null, project);
    const inspection = query.data ?? null;
    const [choice, setChoice] = useState<PortChoice | null>(null);
    const [custom, setCustom] = useState<string | null>(null);
    const [portFor, setPortFor] = useState(settled);

    // A new image starts the port choice over.
    if (portFor !== settled) {
        setPortFor(settled);
        setChoice(null);
        setCustom(null);
    }

    const detected = inspection?.port ?? null;
    const typesPort = detected !== null ? custom !== null : choice === 'web';
    const port: number | null | undefined = typesPort
        ? validPort(custom ?? '')
        : detected !== null
          ? detected
          : choice === 'background'
            ? null
            : undefined;
    const pending =
        draft.trim() !== settled || (parsed !== null && query.isPending);

    return {
        /** The image the answer is about. */
        image: settled,
        parsed,
        inspection,
        pending,
        error: query.error,
        port,
        /** Why the port can't be used yet, or null. */
        problem:
            port === undefined
                ? 'Choose whether it serves a website.'
                : port === null && typesPort
                  ? 'Enter a port from 1 to 65535.'
                  : null,
        field: {
            inspection,
            pending,
            choice,
            onChoice: (next: PortChoice) => {
                setChoice(next);
                setCustom(null);
            },
            custom,
            onCustom: setCustom,
        },
    };
}

/**
 * Detected + Override for the port (design-system §6): the port the image
 * declares with "Detected from the image" and Change; without one, the
 * explicit choice between a website (with its port) and a background
 * process, so an empty field never silently means "no address".
 */
export function PortField({
    inspection,
    pending,
    choice,
    onChoice,
    custom,
    onCustom,
    error,
    id = 'image-port',
}: {
    inspection: Inspection | null;
    pending: boolean;
    choice: PortChoice | null;
    onChoice: (choice: PortChoice) => void;
    custom: string | null;
    onCustom: (value: string | null) => void;
    error?: string;
    /** Prefix of the field ids, for several on one page. */
    id?: string;
}) {
    const detected = inspection?.port ?? null;

    if (pending && !inspection) {
        return (
            <div className="flex flex-col gap-1.5">
                <span className="type-label">Port</span>
                <span className="flex items-center gap-2 type-small text-muted-foreground">
                    <Spinner className="size-3.5" />
                    Looking for the port the image listens on…
                </span>
            </div>
        );
    }

    if (detected !== null) {
        const others = (inspection?.ports ?? []).filter(
            (port) => port !== detected,
        );

        return (
            <DetectedPort
                id={id}
                detected={detected}
                source={
                    others.length > 0
                        ? `Detected from the image, which also declares ${others.join(', ')}`
                        : 'Detected from the image'
                }
                value={custom}
                onChange={onCustom}
                error={error}
            />
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-0.5">
                <span className="type-label">Does it serve a website?</span>
                <span className="type-small text-muted-foreground">
                    {inspection?.status === 'found'
                        ? 'The image doesn’t say which port it listens on.'
                        : 'We couldn’t read the port from the image.'}
                </span>
            </div>
            <OptionCards<PortChoice>
                label="Does it serve a website?"
                value={choice}
                onChange={onChoice}
                options={[
                    {
                        value: 'web',
                        title: 'Yes, a website or API',
                        description:
                            'It gets an address. You enter the port it listens on.',
                    },
                    {
                        value: 'background',
                        title: 'No, it runs in the background',
                        description:
                            'No address, for workers, bots and scheduled jobs.',
                    },
                ]}
            />
            {choice === 'web' && (
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor={id}>Port</Label>
                    <Input
                        id={id}
                        inputMode="numeric"
                        autoFocus
                        placeholder="80"
                        value={custom ?? ''}
                        onChange={(event) =>
                            onCustom(event.target.value.replace(/\D/g, ''))
                        }
                        className="w-28 tabular-nums"
                        aria-invalid={error ? true : undefined}
                    />
                    <p className="type-small text-muted-foreground">
                        The image’s documentation usually names it, often 80,
                        8080 or 3000.
                    </p>
                    {error && (
                        <p className="type-small text-status-error">{error}</p>
                    )}
                </div>
            )}
        </div>
    );
}
