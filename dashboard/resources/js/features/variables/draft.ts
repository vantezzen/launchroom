import type { EnvEntry } from './env-file';

/**
 * Variables of a service that doesn't exist yet: what was typed, added or
 * pasted on New project. The values stay in the page's memory until the
 * project is created; saved variables live on the server
 * (`ServiceVariablesData`).
 */
export type DraftValue = { value: string; secret: boolean };

export type VariablesDraft = {
    values: Record<string, DraftValue>;
    /** What the last paste replaced (null: the key was new), for Undo. */
    undo: Record<string, DraftValue | null> | null;
    /** Databases (by engine) somebody chose for: their connection's values, or the ones here. */
    prefer: Record<string, 'database' | 'own'>;
};

export const EMPTY_DRAFT: VariablesDraft = {
    values: {},
    undo: null,
    prefer: {},
};

/** What the page knows about the app's keys besides the draft. */
export type DraftContext = {
    /** Keys the code or `.env.example` names, in their order. */
    found: string[];
    required: { name: string; reason: string | null }[];
    /** Secrets launchroom creates on the first deploy. */
    generated: string[];
    /** Databases connected to the app, with the keys the connection sets. */
    databases: { engine: string; label: string; keys: string[] }[];
    /** Keys that hold another app's address, with the reference that resolves to it. */
    addresses: Record<string, { service: string; value: string }>;
};

export type DraftRow =
    | {
          kind: 'database';
          key: string;
          keys: string[];
          engine: string;
          label: string;
          /** The host of values typed or pasted here that aren't used. */
          unused: { host: string | null } | null;
      }
    | { kind: 'generated'; key: string }
    | { kind: 'address'; key: string; service: string; value: string }
    | {
          kind: 'value';
          key: string;
          value: string;
          secret: boolean;
          required: boolean;
          reason: string | null;
          /** Not named by the code: added or pasted, so it can be removed. */
          added: boolean;
          /** The database whose value this one replaces. */
          replaces: { engine: string; label: string } | null;
      };

/** Set by launchroom or the build itself, never asked for. */
const PROVIDED = [
    'PORT',
    'NODE_ENV',
    'HOST',
    'HOSTNAME',
    'HOME',
    'PATH',
    'PWD',
    'TZ',
    'CI',
];

/**
 * The host a value points at, or null when it names none. A reference
 * (`${{postgres.PRIVATE_HOST}}`) is resolved on the server, so it counts as
 * a host that can be reached.
 */
export function hostOf(key: string, value: string): string | null {
    if (value.includes('${{')) {
        return value;
    }

    const url =
        /^[a-z][a-z0-9+.-]*:\/\/(?:[^/@]*@)?(\[[^\]]+\]|[^/:?#,]*)/i.exec(
            value,
        );

    if (url) {
        return url[1].replace(/^\[|\]$/g, '') || 'localhost';
    }

    return /(^|_)HOST(NAME)?$/i.test(key) && value !== '' ? value : null;
}

/** Whether only the machine or Compose network the value comes from knows the host. */
export function isLocalHost(host: string): boolean {
    return (
        !host.includes('${{') &&
        (['127.0.0.1', '0.0.0.0', '::1'].includes(host) ||
            host.endsWith('.localhost') ||
            host.endsWith('.local') ||
            host === 'host.docker.internal' ||
            (!host.includes('.') && !host.includes(':')))
    );
}

/**
 * Whether the values here win over the ones of a connected database. A
 * copied development `.env` names localhost, which the server can't reach,
 * so the database wins; a real host elsewhere is somebody's own database.
 */
function prefersOwn(
    draft: VariablesDraft,
    engine: string,
    own: string[],
): boolean {
    const chosen = draft.prefer[engine];

    if (chosen !== undefined) {
        return chosen === 'own';
    }

    return own.some((key) => {
        const host = hostOf(key, draft.values[key].value);

        return host !== null && !isLocalHost(host);
    });
}

/** The draft as the rows of the page, in reading order. */
export function draftRows(
    draft: VariablesDraft,
    context: DraftContext,
): DraftRow[] {
    const databases: DraftRow[] = [];
    const provided = new Set<string>();
    const replaces = new Map<string, { engine: string; label: string }>();

    for (const { engine, label, keys } of context.databases) {
        const free = keys.filter((key) => !provided.has(key));
        const own = free.filter(
            (key) => (draft.values[key]?.value ?? '') !== '',
        );
        const useOwn = own.length > 0 && prefersOwn(draft, engine, own);

        if (useOwn) {
            own.forEach((key) => replaces.set(key, { engine, label }));
        }

        const taken = useOwn ? free.filter((key) => !own.includes(key)) : free;
        taken.forEach((key) => provided.add(key));

        // The keys the code names; the connection sets the others too.
        const named = taken.filter(
            (key) => context.found.includes(key) || own.includes(key),
        );
        const shown =
            named.length > 0 ? named : useOwn ? [] : taken.slice(0, 1);

        if (shown.length > 0) {
            const hosts = own
                .map((key) => hostOf(key, draft.values[key].value))
                .filter((host) => host !== null);

            databases.push({
                kind: 'database',
                key: shown[0],
                keys: shown,
                engine,
                label,
                unused:
                    !useOwn && own.length > 0
                        ? { host: hosts.find(isLocalHost) ?? null }
                        : null,
            });
        }
    }

    const filled = (key: string) => (draft.values[key]?.value ?? '') !== '';
    const row = (key: string): DraftRow => {
        const required = context.required.find((item) => item.name === key);
        const value = draft.values[key];

        return {
            kind: 'value',
            key,
            value: value?.value ?? '',
            secret: value?.secret ?? false,
            required: required !== undefined,
            reason: required?.reason ?? null,
            added: required === undefined && !context.found.includes(key),
            replaces: replaces.get(key) ?? null,
        };
    };
    const generated = context.generated.filter(
        (key) => !provided.has(key) && !filled(key),
    );
    const addresses = Object.entries(context.addresses).filter(
        ([key]) =>
            context.found.includes(key) &&
            !provided.has(key) &&
            draft.values[key] === undefined,
    );
    const set = new Set([
        ...provided,
        ...generated,
        ...addresses.map(([key]) => key),
    ]);
    const keys = [
        ...context.required.map((item) => item.name),
        ...context.found.filter(
            (key) => !PROVIDED.includes(key) || draft.values[key],
        ),
        ...Object.keys(draft.values),
    ].filter((key, index, all) => !set.has(key) && all.indexOf(key) === index);

    return [
        ...databases,
        ...generated.map((key): DraftRow => ({ kind: 'generated', key })),
        ...addresses.map(([key, address]): DraftRow => ({
            kind: 'address',
            key,
            ...address,
        })),
        ...keys.map(row),
    ];
}

/** The rows to create with the service: nothing a database or launchroom sets. */
export function draftPayload(
    rows: DraftRow[],
): { key: string; value: string; secret: boolean }[] {
    return rows.flatMap((row) =>
        row.kind === 'address'
            ? [{ key: row.key, value: row.value, secret: false }]
            : row.kind === 'value' && row.value !== ''
              ? [{ key: row.key, value: row.value, secret: row.secret }]
              : [],
    );
}

/** Required variables without a value. */
export function missingKeys(rows: DraftRow[]): string[] {
    return rows
        .filter((row) => row.kind === 'value' && row.required && !row.value)
        .map((row) => row.key);
}

export function setDraftValue(
    draft: VariablesDraft,
    key: string,
    value: DraftValue,
): VariablesDraft {
    return { ...draft, values: { ...draft.values, [key]: value } };
}

export function removeDraftValue(
    draft: VariablesDraft,
    key: string,
): VariablesDraft {
    const { [key]: _, ...values } = draft.values;

    return { ...draft, values };
}

/** Adds a parsed `.env`; the same keys are replaced. */
export function pasteIntoDraft(
    draft: VariablesDraft,
    entries: EnvEntry[],
): VariablesDraft {
    return {
        ...draft,
        values: {
            ...draft.values,
            ...Object.fromEntries(
                entries.map(({ key, value, secret }) => [
                    key,
                    { value, secret },
                ]),
            ),
        },
        undo: Object.fromEntries(
            entries.map(({ key }) => [key, draft.values[key] ?? null]),
        ),
    };
}

/** Takes the last paste back and keeps what was typed into other keys. */
export function undoPaste(draft: VariablesDraft): VariablesDraft {
    const values = { ...draft.values };

    for (const [key, before] of Object.entries(draft.undo ?? {})) {
        if (before === null) {
            delete values[key];
        } else {
            values[key] = before;
        }
    }

    return { ...draft, values, undo: null };
}

export function preferFor(
    draft: VariablesDraft,
    engine: string,
    source: 'database' | 'own',
): VariablesDraft {
    return { ...draft, prefer: { ...draft.prefer, [engine]: source } };
}
