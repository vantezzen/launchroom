import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useSettled } from '@/hooks/use-settled';
import { RequestFailed, requestJson } from '@/lib/http';
import { branches, index as repositories } from '@/routes/git/repositories';
import { preview as composePreview } from '@/routes/projects/compose';
import {
    address,
    image as imageInspect,
    inspect,
} from '@/routes/projects/import';

type Repository = App.Data.Git.GitRepositoryData;
type Inspection = App.Data.Projects.RepositoryInspectionData;
type ComposePreview = App.Data.Blueprints.ComposePreviewData;

const newProjectKeys = {
    all: ['new-project'] as const,
    repositories: (search = '') =>
        [...newProjectKeys.all, 'repositories', search] as const,
    branches: (repository: string) =>
        [...newProjectKeys.all, 'branches', repository] as const,
    inspection: (repository: string, branch: string) =>
        [...newProjectKeys.all, 'inspection', repository, branch] as const,
    composePreview: (payload: unknown) =>
        [...newProjectKeys.all, 'compose-preview', payload] as const,
    addresses: (name: string, services: string[]) =>
        [...newProjectKeys.all, 'addresses', name, ...services] as const,
    image: (image: string, project?: string) =>
        [...newProjectKeys.all, 'image', image, project ?? null] as const,
};

export function failureMessage(
    error: unknown,
    fallback: string,
): string | null {
    if (error === null || error === undefined) {
        return null;
    }

    return error instanceof RequestFailed ? error.message : fallback;
}

/**
 * The repositories the team's git connections reach, recent pushes first.
 * The last answer stays while the next search loads.
 */
export function useRepositories(search: string, connected: boolean) {
    const settled = useSettled(search, 200);

    return useQuery({
        queryKey: newProjectKeys.repositories(settled),
        queryFn: ({ signal }) =>
            requestJson<{ repositories: Repository[] }>(
                'get',
                repositories({ query: { search: settled || undefined } }).url,
                undefined,
                signal,
            ),
        enabled: connected,
        retry: false,
        placeholderData: keepPreviousData,
        select: (data) => data.repositories,
    });
}

/** The free addresses the project would get, in the order of its services. */
export function usePredictedAddresses(name: string, services: string[]) {
    const asked = useSettled(
        JSON.stringify([name.trim(), services.map((item) => item.trim())]),
        400,
    );
    const [project, list] = JSON.parse(asked) as [string, string[]];

    return useQuery({
        queryKey: newProjectKeys.addresses(project, list),
        queryFn: ({ signal }) =>
            requestJson<App.Data.Projects.AddressPredictionData>(
                'get',
                address({ query: { name: project, services: list } }).url,
                undefined,
                signal,
            ),
        enabled: project !== '' && list.length > 0 && !list.includes(''),
        retry: false,
        staleTime: 60_000,
        placeholderData: keepPreviousData,
        select: (data) => data.hostnames,
    });
}

/**
 * The repository a reload or Back comes back to (`?repository=…`): null
 * when there is none or it is no longer listed.
 */
export function useRepositoryById(id: string | null) {
    return useQuery({
        queryKey: newProjectKeys.repositories(),
        queryFn: ({ signal }) =>
            requestJson<{ repositories: Repository[] }>(
                'get',
                repositories().url,
                undefined,
                signal,
            ),
        enabled: id !== null,
        retry: false,
        select: (data) =>
            data.repositories.find((repository) => repository.id === id) ??
            null,
    });
}

/** The branch names of a repository, for the switcher. */
export function useRepositoryBranches(repository: string | null) {
    return useQuery({
        queryKey: newProjectKeys.branches(repository ?? ''),
        queryFn: ({ signal }) =>
            requestJson<{ branches: { name: string }[] }>(
                'get',
                branches(repository ?? '').url,
                undefined,
                signal,
            ).then((data) => data.branches.map((branch) => branch.name)),
        enabled: repository !== null,
        retry: false,
    });
}

/**
 * "We looked at your repo": apps and suggested databases. Kept until the
 * page goes away, so editing the choices never races a refetch.
 */
export function useRepositoryInspection(
    repository: string | null,
    branch: string,
) {
    return useQuery({
        queryKey: newProjectKeys.inspection(repository ?? '', branch),
        queryFn: ({ signal }) =>
            requestJson<Inspection>(
                'get',
                inspect({ query: { repository: repository ?? '', branch } })
                    .url,
                undefined,
                signal,
            ),
        enabled: repository !== null && branch !== '',
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
    });
}

/**
 * What a Compose file becomes, half a second after the last edit. The last
 * answer stays on screen while the next one loads.
 */
export function useComposePreview(payload: object, ready: boolean) {
    const debounced = useSettled(payload, 500);

    return useQuery({
        queryKey: newProjectKeys.composePreview(debounced),
        queryFn: ({ signal }) =>
            requestJson<ComposePreview>(
                'post',
                composePreview().url,
                debounced,
                signal,
            ),
        enabled: ready,
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
        placeholderData: keepPreviousData,
    });
}

/**
 * What the registry says about an image before the project exists (U04):
 * found or not, and the ports it declares. Kept for a few minutes so going
 * back and forth between the start screen and the image step is instant.
 * `project` is the project the image is added to: people who may add
 * services to it can read images without being able to create projects.
 */
export function useImageInspection(image: string | null, project?: string) {
    return useQuery({
        queryKey: newProjectKeys.image(image ?? '', project),
        queryFn: ({ signal }) =>
            requestJson<App.Data.Projects.ImageInspectionData>(
                'get',
                imageInspect({
                    query: { image: image ?? '', project },
                }).url,
                undefined,
                signal,
            ),
        enabled: image !== null && image !== '',
        retry: false,
        staleTime: 5 * 60_000,
    });
}
