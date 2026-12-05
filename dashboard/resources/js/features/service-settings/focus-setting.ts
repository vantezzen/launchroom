/**
 * `?focus=<field>` on a settings page (D118's "Open Scaling" fix buttons,
 * D121): which `data-setting` rows to bring into view, first match wins.
 * Failure fixes name a field of the service's settings (`startCommand`,
 * `memory`); anything else that reads like an anchor (`health-path`) is
 * taken as one.
 */
const FIELD_ANCHORS: Record<string, readonly string[]> = {
    startCommand: ['start-command'],
    image: ['image'],
    memory: ['replica-size', 'replicas'],
    cpus: ['replica-size'],
    replicas: ['replicas', 'replica-size'],
    placement: ['placement'],
    healthcheck: ['health-check', 'health-path'],
    port: ['port'],
    releaseCommand: ['release-command'],
    shortGap: ['short-gap'],
    branch: ['branch'],
    rootDirectory: ['root-directory'],
};

const ANCHOR = /^[a-z][a-z0-9-]{0,40}$/;

export function focusAnchors(field: string | null): string[] {
    if (field === null || field === '') {
        return [];
    }

    if (Object.hasOwn(FIELD_ANCHORS, field)) {
        return [...FIELD_ANCHORS[field]];
    }

    return ANCHOR.test(field) ? [field] : [];
}

/** The `focus` query value of `search` ("?focus=memory&x=1" → "memory"). */
export function focusParam(search: string): string | null {
    return new URLSearchParams(search).get('focus');
}

/** `search` without `focus`, for replacing the URL once the field is shown. */
export function withoutFocus(search: string): string {
    const params = new URLSearchParams(search);
    params.delete('focus');
    const rest = params.toString();

    return rest === '' ? '' : `?${rest}`;
}
