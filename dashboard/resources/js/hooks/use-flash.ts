import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** Flash data that arrives once with a visit (a secret shown once, a test's answer). */
export function useFlash<T>(key: string): T | null {
    const [value, setValue] = useState<T | null>(null);

    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash as
                    | Record<string, unknown>
                    | undefined;

                if (flash && key in flash) {
                    setValue(flash[key] as T);
                }
            }),
        [key],
    );

    return value;
}
