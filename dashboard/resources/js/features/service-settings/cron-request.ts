/**
 * A request-path cron's settings (D139, `ScheduleSettings.request`): the
 * path and method it requests on its app and its fixed headers. Vercel's
 * convention, `Authorization: Bearer ${CRON_SECRET}`, is one switch; the
 * value is filled from the cron's variables on the server, never here.
 */
import { grammar } from '@/types/grammar.generated';

export const CRON_SECRET_HEADER = 'Authorization';
export const CRON_SECRET_VALUE = 'Bearer ${CRON_SECRET}';

export type RequestDraft = {
    method: App.Enums.CronRequestMethod;
    path: string;
    cronSecret: boolean;
    headers: App.Data.Services.CronRequestHeader[];
};

export function isCronSecretHeader(
    header: App.Data.Services.CronRequestHeader,
): boolean {
    return (
        header.name.toLowerCase() === CRON_SECRET_HEADER.toLowerCase() &&
        header.value === CRON_SECRET_VALUE
    );
}

export function sendsCronSecret(
    request: App.Data.Services.CronRequest,
): boolean {
    return request.headers.some(isCronSecretHeader);
}

/** The request the form saves: its headers, then the CRON_SECRET one. */
export function requestOf(draft: RequestDraft): App.Data.Services.CronRequest {
    const headers = draft.headers
        .map((header) => ({ name: header.name.trim(), value: header.value }))
        .filter((header) => header.name !== '' || header.value !== '');

    return {
        method: draft.method,
        path: draft.path.trim(),
        headers: draft.cronSecret
            ? [
                  ...headers,
                  { name: CRON_SECRET_HEADER, value: CRON_SECRET_VALUE },
              ]
            : headers,
    };
}

/** The check launchroomd makes on a path, said in words; null when it is fine. */
export function pathProblem(path: string): string | null {
    const value = path.trim();

    if (!value.startsWith('/')) {
        return 'Start the path with /, for example /api/cron.';
    }

    if (value.startsWith('//')) {
        return 'Use a path on the app, starting with a single /.';
    }

    if (!grammar.httpPath.test(value)) {
        return 'Encode spaces and other characters, such as a space as %20.';
    }

    return null;
}
