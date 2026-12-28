import { useEffect, useEffectEvent } from 'react';
import { looksLikeEnv } from './env-paste';

/** A `.env` pasted anywhere outside a field or dialog (docs/06 §3.4). */
export function useEnvPaste(enabled: boolean, onEnv: (text: string) => void) {
    const received = useEffectEvent(onEnv);

    useEffect(() => {
        if (!enabled) {
            return;
        }

        const onPaste = (event: ClipboardEvent) => {
            const target = event.target as HTMLElement | null;

            if (
                target?.closest(
                    'input, textarea, select, [contenteditable="true"], [role="dialog"]',
                )
            ) {
                return;
            }

            const text = event.clipboardData?.getData('text') ?? '';

            if (looksLikeEnv(text)) {
                event.preventDefault();
                received(text);
            }
        };

        document.addEventListener('paste', onPaste);

        return () => document.removeEventListener('paste', onPaste);
    }, [enabled]);
}
