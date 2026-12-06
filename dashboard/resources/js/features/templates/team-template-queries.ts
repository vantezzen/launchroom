import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { requestJson } from '@/lib/http';
import { check } from '@/routes/team-templates';

type Check = App.Data.Templates.TemplateCheckData;

export type TemplateSource = App.Enums.Templates.TeamTemplateSource;

function useDebounced<T>(value: T, ms: number): T {
    const [debounced, setDebounced] = useState(value);

    useEffect(() => {
        const timer = window.setTimeout(() => setDebounced(value), ms);

        return () => window.clearTimeout(timer);
    }, [value, ms]);

    return debounced;
}

/**
 * The live check of a template someone adds (D136), half a second after
 * the last edit (a URL waits a little longer, since it is fetched). The
 * last answer stays on screen while the next one loads.
 */
export function useTemplateCheck(
    payload: {
        source: TemplateSource;
        content: string | null;
        url: string | null;
    },
    ready: boolean,
) {
    const debounced = useDebounced(
        payload,
        payload.source === 'url' ? 700 : 400,
    );
    const settled = debounced === payload;

    const query = useQuery({
        queryKey: ['team-templates', 'check', debounced] as const,
        queryFn: ({ signal }) =>
            requestJson<Check>('post', check().url, debounced, signal),
        enabled: ready,
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
        placeholderData: keepPreviousData,
    });

    return { ...query, settled };
}
