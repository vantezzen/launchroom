import { describe, expect, it } from 'vite-plus/test';
import { paletteFilter, paletteValue, stem } from './ranking';
import type { PaletteTier } from './ranking';

type Row = { tier: PaletteTier; label: string; keywords?: string; id?: string };

/**
 * What the palette holds inside the acme-store project with web open,
 * shaped like command-palette.tsx builds it.
 */
const rows: Row[] = [
    // Navigate (the sidebar) and the project's pages.
    { tier: 'page', label: 'Projects', keywords: 'apps home' },
    { tier: 'page', label: 'Servers', keywords: 'machines hosts fleet' },
    { tier: 'page', label: 'Logs', keywords: 'search logs all projects' },
    {
        tier: 'page',
        label: 'Activity',
        keywords: 'alerts feed events history what happened',
    },
    {
        tier: 'page',
        label: 'Settings',
        keywords: 'team account preferences backups storage restore members',
    },
    {
        tier: 'page',
        label: 'Deployments',
        keywords: 'go deployments of this project',
    },
    // Settings pages while typing.
    {
        tier: 'page',
        label: 'Backups',
        keywords:
            'settings Team backup restore snapshots storage bucket s3 r2 recovery kit passphrase',
    },
    {
        tier: 'page',
        label: 'Dashboard domain',
        keywords: 'settings This launchroom url address https',
    },
    {
        tier: 'page',
        label: 'Network',
        keywords:
            'settings This launchroom apps domain mesh private network tls certificates',
    },
    {
        tier: 'page',
        label: 'API tokens',
        keywords: 'settings Account cli token api access',
    },
    // Create.
    {
        tier: 'page',
        label: 'Add domain to web',
        keywords: 'add domain to web custom domain dns',
    },
    {
        tier: 'page',
        label: 'New project',
        keywords: 'new project deploy repository url template create',
    },
    // The open project's services and their commands.
    {
        tier: 'context',
        label: 'web App in acme-store',
        keywords: 'service',
        id: 'svc_01JC9KBXAQ4BCKUP7ZZW3E8T5M',
    },
    {
        tier: 'context',
        label: 'Logs of web',
        keywords: 'acme-store runtime tail live output errors',
    },
    {
        tier: 'context',
        label: 'Variables of web',
        keywords: 'acme-store env secrets environment',
    },
    {
        tier: 'context',
        label: 'Domains of web',
        keywords: 'acme-store custom dns https certificate address',
    },
    {
        tier: 'context',
        label: 'Redeploy web',
        keywords: 'acme-store deploy rebuild',
    },
    {
        tier: 'context',
        label: 'Roll back web',
        keywords: 'acme-store rollback undo revert previous version',
    },
    // Another project's service, whose ULID once matched "backup".
    {
        tier: 'object',
        label: 'uvicorn-dockerfile App in apps',
        keywords: 'service',
        id: 'svc_01JBACKUPQ4BCKUP7ZZW3E8T5M',
    },
    {
        tier: 'command',
        label: 'Add variable to Uptime Kuma',
        keywords: 'uptime-kuma env secret new',
        id: 'add-variable-svc_01JBACKUP',
    },
    {
        tier: 'command',
        label: 'Variables of postgres',
        keywords: 'listmonk env secrets environment',
    },
];

/** cmdk's job: score every row, drop zeros, highest first. */
function rank(search: string): string[] {
    return rows
        .map((row) => ({
            label: row.label,
            score: paletteFilter(
                paletteValue(row.tier, row.label, row.id ?? row.label),
                search,
                (row.keywords ?? '').split(' '),
            ),
        }))
        .filter((row) => row.score > 0)
        .sort((a, b) => b.score - a.score)
        .map((row) => row.label);
}

describe('⌘K ranking (U05)', () => {
    it('finds Settings → Backups first for "backup", never an id', () => {
        expect(rank('backup')[0]).toBe('Backups');
        expect(rank('backups')[0]).toBe('Backups');
        expect(rank('backup')).not.toContain('Add variable to Uptime Kuma');
        expect(rank('backup')).not.toContain('uvicorn-dockerfile App in apps');
    });

    it('finds the open service’s domains first for "domain"', () => {
        expect(rank('domain')[0]).toBe('Domains of web');
        expect(rank('domains')[0]).toBe('Domains of web');
    });

    it('understands "custom domain" and leaves out what has nothing to do with it', () => {
        const found = rank('custom domain');

        expect(found.slice(0, 2).sort()).toEqual([
            'Add domain to web',
            'Domains of web',
        ]);
        expect(found).not.toContain('Logs of web');
    });

    it('offers Roll back for "rollback", "roll back" and "undo"', () => {
        expect(rank('rollback')[0]).toBe('Roll back web');
        expect(rank('roll back')[0]).toBe('Roll back web');
        expect(rank('undo')[0]).toBe('Roll back web');
    });

    it('puts pages above commands of other projects for one word', () => {
        const found = rank('variables');

        expect(found[0]).toBe('Variables of web');
        expect(found.indexOf('Variables of web')).toBeLessThan(
            found.indexOf('Variables of postgres'),
        );
    });

    it('reads synonyms: env, vars and dns', () => {
        expect(rank('env')[0]).toBe('Variables of web');
        expect(rank('env vars')[0]).toBe('Variables of web');
        expect(rank('dns').slice(0, 2).sort()).toEqual([
            'Add domain to web',
            'Domains of web',
        ]);
    });

    it('lets "api logs"-style queries reach a service command', () => {
        expect(rank('web logs')[0]).toBe('Logs of web');
    });

    it('ranks a row named exactly what was typed above rows that only start with it', () => {
        expect(rank('logs')[0]).toBe('Logs');
    });

    it('shows everything for an empty search and the docs row last', () => {
        expect(paletteFilter(paletteValue('object', 'web'), '  ')).toBe(1);
        expect(
            paletteFilter(paletteValue('fallback', 'Search the docs'), 'zzz'),
        ).toBeGreaterThan(0);
        expect(
            paletteFilter(paletteValue('fallback', 'Search the docs'), 'zzz'),
        ).toBeLessThan(0.01);
    });

    it('treats plurals as one word', () => {
        expect(stem('backups')).toBe('backup');
        expect(stem('dns')).toBe('dns');
        expect(stem('access')).toBe('access');
    });
});
