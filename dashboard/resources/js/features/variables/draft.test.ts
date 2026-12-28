import { expect, test } from 'vite-plus/test';
import {
    EMPTY_DRAFT,
    draftPayload,
    draftRows,
    hostOf,
    isLocalHost,
    missingKeys,
    pasteIntoDraft,
    preferFor,
    setDraftValue,
    undoPaste,
} from './draft';
import type { DraftContext } from './draft';
import { parseEnvFile } from './env-file';

const context: DraftContext = {
    found: ['DATABASE_URL', 'AUTH_SECRET', 'STRIPE_SECRET_KEY', 'PORT'],
    required: [],
    generated: ['AUTH_SECRET'],
    databases: [
        { engine: 'postgres', label: 'PostgreSQL', keys: ['DATABASE_URL'] },
    ],
    addresses: {},
};
const paste = (text: string) =>
    pasteIntoDraft(EMPTY_DRAFT, parseEnvFile(text).entries);
const kinds = (rows: ReturnType<typeof draftRows>) =>
    rows.map((row) => `${row.kind} ${row.key}`);

test('found keys say where their value comes from', () => {
    const rows = draftRows(EMPTY_DRAFT, context);

    expect(kinds(rows)).toEqual([
        'database DATABASE_URL',
        'generated AUTH_SECRET',
        'value STRIPE_SECRET_KEY',
    ]);
    expect(draftPayload(rows)).toEqual([]);
});

test('a pasted localhost database gives way to the connected one', () => {
    const draft = paste(
        'DATABASE_URL=postgres://u:p@localhost:5432/shop\nAUTH_SECRET=dev\nNAME="Acme Shop"',
    );
    const rows = draftRows(draft, context);

    expect(rows[0]).toMatchObject({
        kind: 'database',
        unused: { host: 'localhost' },
    });
    expect(draftPayload(rows)).toEqual([
        { key: 'AUTH_SECRET', value: 'dev', secret: true },
        { key: 'NAME', value: 'Acme Shop', secret: false },
    ]);

    const kept = draftRows(preferFor(draft, 'postgres', 'own'), context);
    expect(draftPayload(kept)).toContainEqual({
        key: 'DATABASE_URL',
        value: 'postgres://u:p@localhost:5432/shop',
        secret: true,
    });
});

test('a pasted database elsewhere is kept, and the connected one can be chosen', () => {
    const draft = paste('DATABASE_URL=postgres://u:p@db.example.com/shop');

    expect(
        draftRows(draft, context).find((row) => row.key === 'DATABASE_URL'),
    ).toMatchObject({
        kind: 'value',
        replaces: { engine: 'postgres', label: 'PostgreSQL' },
    });
    expect(
        draftPayload(
            draftRows(preferFor(draft, 'postgres', 'database'), context),
        ),
    ).toEqual([]);
});

test('the keys of one connection are one row and decided together', () => {
    const keys = ['DB_CONNECTION', 'DB_HOST', 'DB_PASSWORD'];
    const laravel = {
        ...context,
        found: keys,
        generated: [],
        databases: [{ engine: 'mysql', label: 'MySQL', keys }],
    };

    expect(
        draftRows(paste('DB_HOST=127.0.0.1\nDB_PASSWORD=x'), laravel),
    ).toEqual([
        {
            kind: 'database',
            key: 'DB_CONNECTION',
            keys,
            engine: 'mysql',
            label: 'MySQL',
            unused: { host: '127.0.0.1' },
        },
    ]);
    expect(
        draftPayload(
            draftRows(paste('DB_HOST=db.example.com\nDB_PASSWORD=x'), laravel),
        ).map((row) => row.key),
    ).toEqual(['DB_HOST', 'DB_PASSWORD']);
});

test('a required variable is missing until it has a value', () => {
    const rails = {
        ...context,
        required: [{ name: 'RAILS_MASTER_KEY', reason: null }],
    };

    expect(missingKeys(draftRows(EMPTY_DRAFT, rails))).toEqual([
        'RAILS_MASTER_KEY',
    ]);
    expect(
        missingKeys(
            draftRows(
                setDraftValue(EMPTY_DRAFT, 'RAILS_MASTER_KEY', {
                    value: 'x',
                    secret: true,
                }),
                rails,
            ),
        ),
    ).toEqual([]);
});

test('undo takes the paste back and keeps the rest', () => {
    const typed = setDraftValue(EMPTY_DRAFT, 'A', {
        value: '1',
        secret: false,
    });
    const pasted = pasteIntoDraft(typed, parseEnvFile('A=2\nB=3').entries);
    const later = setDraftValue(pasted, 'C', { value: '4', secret: false });

    expect(undoPaste(later).values).toEqual({
        A: { value: '1', secret: false },
        C: { value: '4', secret: false },
    });
});

test('an address of another app becomes a reference', () => {
    const rows = draftRows(EMPTY_DRAFT, {
        ...context,
        found: ['PUBLIC_API_URL'],
        generated: [],
        databases: [],
        addresses: {
            PUBLIC_API_URL: { service: 'api', value: '${{api.PUBLIC_URL}}' },
        },
    });

    expect(draftPayload(rows)).toEqual([
        { key: 'PUBLIC_API_URL', value: '${{api.PUBLIC_URL}}', secret: false },
    ]);
});

test.each([
    ['DATABASE_URL', 'postgres://u:p@localhost:5432/x', 'localhost', true],
    ['REDIS_URL', 'redis://cache:6379', 'cache', true],
    ['URL', 'postgres:///x', 'localhost', true],
    ['DB_HOST', 'db.example.com', 'db.example.com', false],
    ['URL', 'postgres://u:p@10.0.0.4/x', '10.0.0.4', false],
    ['URL', 'http://[::1]:80', '::1', true],
])('%s=%s points to %s', (key, value, host, local) => {
    expect(hostOf(key, value)).toBe(host);
    expect(isLocalHost(host)).toBe(local);
});
