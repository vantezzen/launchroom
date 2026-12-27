import { useEffect, useRef } from 'react';
import { Callout } from '@/components/patterns/callout';
import { unshownErrors } from '@/lib/form-errors';
import type { FormErrorBag } from '@/lib/form-errors';

/**
 * The errors of a rejected form that none of its fields shows, beside the
 * button that sent it (design-system §6). Without any, it takes the reader
 * to the first marked field instead, which can be far above the button.
 */
export function FormErrors({
    errors,
    shown,
    subject,
    title,
}: {
    errors: FormErrorBag;
    /** Paths with a message of their own on the page; `inputs.*` covers all below. */
    shown: string[];
    /** Names what an error is about ("api"), when the message can't. */
    subject?: (path: string) => string | null;
    /** What didn't happen: "The project wasn’t created". */
    title: string;
}) {
    const marker = useRef<HTMLSpanElement>(null);
    const unshown = unshownErrors(errors, shown, subject);
    const none = unshown.length === 0;

    useEffect(() => {
        if (Object.keys(errors).length === 0 || !none) {
            return;
        }

        const form =
            marker.current?.closest('[role="dialog"], main') ?? document;
        const field = form.querySelector<HTMLElement>('[aria-invalid="true"]');
        field?.focus({ preventScroll: true });
        field?.scrollIntoView({ block: 'center' });
        // Once per answer, not when a field is edited afterwards.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [errors]);

    if (none) {
        return <span ref={marker} hidden />;
    }

    const marked =
        unshownErrors(errors, []).length > unshown.length
            ? 'Fields above are marked too.'
            : null;

    return (
        <Callout tone="error" title={title} role="alert">
            {unshown.length === 1 ? (
                <p>
                    <Line {...unshown[0]} />
                </p>
            ) : (
                <ul className="flex flex-col gap-1">
                    {unshown.map((error) => (
                        <li key={`${error.subject}${error.message}`}>
                            <Line {...error} />
                        </li>
                    ))}
                </ul>
            )}
            {marked && <p>{marked}</p>}
        </Callout>
    );
}

function Line({
    subject,
    message,
}: {
    subject: string | null;
    message: string;
}) {
    return (
        <>
            {subject && (
                <span className="font-medium text-foreground">{subject}: </span>
            )}
            {message}
        </>
    );
}
