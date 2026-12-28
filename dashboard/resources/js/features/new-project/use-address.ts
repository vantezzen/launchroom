import { useEffect, useEffectEvent, useState } from 'react';
import { useSettled } from '@/hooks/use-settled';
import { RequestFailed, requestJson } from '@/lib/http';
import { addUrl, checkUrl } from '@/routes/projects/import';
import { parseImageReference, startKind } from './image-reference';
import { useImageInspection } from './queries';
import { parseRepositoryUrl } from './repository-url';

export type CheckedRepository = App.Data.Git.PublicRepositoryData;
type Repository = App.Data.Git.GitRepositoryData;

type State = { url: string } & (
    | { kind: 'checking' }
    | { kind: 'checked'; result: CheckedRepository }
    | { kind: 'failed'; message: string }
    | { kind: 'adding'; result: CheckedRepository }
);

export function checkRepository(
    url: string,
    signal?: AbortSignal,
): Promise<CheckedRepository> {
    return requestJson<CheckedRepository>(
        'get',
        checkUrl({ query: { url } }).url,
        undefined,
        signal,
    );
}

/** The picker row of a checked repository: the connected one, else it is added by URL. */
export function repositoryOf(checked: CheckedRepository): Promise<Repository> {
    return checked.repository
        ? Promise.resolve(checked.repository)
        : requestJson<Repository>('post', addUrl().url, { url: checked.url });
}

function messageOf(failure: unknown, fallback: string): string {
    return failure instanceof RequestFailed ? failure.message : fallback;
}

/**
 * Reads the address in the New project field: a git URL over the server
 * (branches, matching template, who can reach it) or an image at its
 * registry. Both a moment after typing stops, or at once with `check()`.
 */
export function useAddress(input: string, enabled: boolean) {
    const value = input.trim();
    const isImage = enabled && startKind(value) === 'image';
    const image = isImage ? parseImageReference(value) : null;
    const settled = useSettled(value, 500);
    const imageQuery = useImageInspection(
        isImage && settled === value ? value : null,
    );
    const parsed = parseRepositoryUrl(enabled && !isImage ? value : '');
    const url = parsed.ok ? parsed.fullName : null;
    const [state, setState] = useState<State | null>(null);
    const current = state !== null && state.url === url ? state : null;
    const result =
        current?.kind === 'checked' || current?.kind === 'adding'
            ? current.result
            : null;

    const check = async (
        signal?: AbortSignal,
    ): Promise<CheckedRepository | null> => {
        if (url === null) {
            return null;
        }

        setState({ kind: 'checking', url });

        try {
            const checked = await checkRepository(value, signal);
            setState({ kind: 'checked', url, result: checked });

            return checked;
        } catch (failure) {
            if (!signal?.aborted) {
                setState({
                    kind: 'failed',
                    url,
                    message: messageOf(
                        failure,
                        'Checking the repository failed. Try again.',
                    ),
                });
            }

            return null;
        }
    };

    const started = useEffectEvent(() => current !== null);
    const start = useEffectEvent((signal: AbortSignal) => void check(signal));

    useEffect(() => {
        if (url === null || started()) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => start(controller.signal), 500);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [url]);

    /** The repository to continue with; null when it can't be used. */
    const add = async (): Promise<{
        repository: Repository;
        branch: string | null;
    } | null> => {
        const checked = result ?? (await check());

        if (checked === null || checked.problem !== null || url === null) {
            return null;
        }

        setState({ kind: 'adding', url, result: checked });

        try {
            return {
                repository: await repositoryOf(checked),
                branch: checked.branch ?? checked.defaultBranch,
            };
        } catch (failure) {
            setState({
                kind: 'failed',
                url,
                message: messageOf(
                    failure,
                    'Adding the repository failed. Try again.',
                ),
            });

            return null;
        }
    };

    return {
        isImage,
        image,
        inspection: isImage ? (imageQuery.data ?? null) : null,
        readingImage: isImage && (settled !== value || imageQuery.isFetching),
        parsed,
        result,
        /** `checking` and `adding` are in flight. */
        phase: current?.kind ?? null,
        failure: current?.kind === 'failed' ? current.message : null,
        check,
        add,
    };
}
