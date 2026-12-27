import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';

type Target = { url: string; method: 'post' | 'put' | 'patch' | 'delete' };

/** One storage action as an Inertia visit; a refusal is said in a toast. */
export function useStorageAction(): {
    busy: boolean;
    run: (
        target: Target,
        data?: Record<string, string | boolean>,
        onSuccess?: () => void,
        only?: string[],
    ) => Promise<void>;
} {
    const [busy, setBusy] = useState(false);

    return {
        busy,
        run: (target, data = {}, onSuccess, only = []) =>
            new Promise((resolve) => {
                setBusy(true);
                router.visit(target.url, {
                    method: target.method,
                    data,
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess,
                    only,
                    onError: (errors) => {
                        const [first] = Object.values(errors);

                        toast.error(
                            first ?? 'That didn’t work. Try again in a moment.',
                        );
                    },
                    onFinish: () => {
                        setBusy(false);
                        resolve();
                    },
                });
            }),
    };
}
