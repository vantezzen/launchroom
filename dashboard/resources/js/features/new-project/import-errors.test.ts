import { expect, test } from 'vite-plus/test';
import { importErrorSubject } from './import-errors';

const web = { name: 'web', variables: [], processes: [] };
const api = {
    name: 'api',
    variables: [{ key: 'STRIPE_KEY' }],
    processes: [{ name: 'queue' }],
};
const sent = { apps: [web, api], databases: [{ name: 'postgres' }] };

test.each([
    ['apps.0.externals', 'web'],
    ['apps.1.variables.0.value', 'api, STRIPE_KEY'],
    ['apps.1.secrets.RAILS_MASTER_KEY', 'api, RAILS_MASTER_KEY'],
    ['apps.1.processes.0.command', 'api, queue'],
    ['databases.0.name', 'postgres'],
    ['apps.7.externals', null],
    ['apps', null],
    ['repository', null],
])('%s is about %s', (path, subject) => {
    expect(importErrorSubject(sent, path)).toBe(subject);
});

test('one app needs no name', () => {
    const one = { ...sent, apps: [api] };

    expect(importErrorSubject(one, 'apps.0.externals')).toBeNull();
    expect(importErrorSubject(one, 'apps.0.variables.0.value')).toBe(
        'STRIPE_KEY',
    );
    expect(importErrorSubject(null, 'apps.0.externals')).toBeNull();
});
