import { describe, expect, test } from 'vitest';
import { backupFact } from './backup-fact';
import {
    brokenReferencesLabel,
    firstDeployProgress,
    securityUpdates,
} from './node-facts';

const step = (
    label: string,
    status: App.Data.Instance.FirstAppStepData['status'],
): App.Data.Instance.FirstAppStepData => ({
    label,
    status,
    startedAt: null,
    finishedAt: null,
});

describe('first deploy progress', () => {
    test('names the running step and counts the done ones', () => {
        expect(
            firstDeployProgress({
                deploymentId: 'dpl_1',
                startedAt: null,
                lastLine: null,
                steps: [
                    step('Build', 'succeeded'),
                    step('Start', 'running'),
                    step('Health check', 'pending'),
                    step('Route', 'pending'),
                ],
            }),
        ).toEqual({ current: step('Start', 'running'), done: 1, total: 4 });
    });

    test('before anything runs, the next step is the current one', () => {
        expect(
            firstDeployProgress({
                deploymentId: 'dpl_1',
                startedAt: null,
                lastLine: null,
                steps: [step('Start', 'pending'), step('Route', 'pending')],
            }).current?.label,
        ).toBe('Start');
    });
});

test('broken references in words', () => {
    expect(brokenReferencesLabel(1)).toBe('1 broken reference');
    expect(brokenReferencesLabel(3)).toBe('3 broken references');
});

test('security updates lead to the finding, or the Security page for several', () => {
    const node = {
        id: 'svc_1',
        securityUpdates: 1,
        securityFinding: 'fnd_1',
    } as App.Data.Canvas.CanvasNodeData;

    expect(securityUpdates(node)?.count).toBe(1);
    expect(securityUpdates(node)?.href).toContain('fnd_1');
    expect(
        securityUpdates({ ...node, securityUpdates: 5, securityFinding: null })
            ?.href,
    ).toContain('service=svc_1');
    expect(securityUpdates({ ...node, securityUpdates: 0 })).toBeNull();
});

describe('backup fact', () => {
    const now = Date.parse('2026-11-21T12:00:00Z');
    const health = (
        status: App.Enums.Backups.BackupHealth,
        lastSuccessfulAt: string | null = null,
    ) =>
        ({
            status,
            lastSuccessfulAt,
            nextRunAt: null,
            lastError: null,
        }) as App.Data.Backups.ServiceBackupStatusData;

    test('a recent backup with a passed test restore says both', () => {
        expect(
            backupFact(
                health('ok', '2026-11-21T09:00:00Z'),
                '2026-11-16T03:00:00Z',
                now,
            ),
        ).toEqual({
            state: 'active',
            label: 'Backed up 3h ago',
            tested: 'Restore tested 5d ago',
        });
    });

    test('without a backup destination the data is not protected yet', () => {
        expect(backupFact(health('unconfigured'), null, now)).toMatchObject({
            state: 'warning',
            label: 'Not protected yet',
        });
    });

    test('a failing backup never claims a tested restore', () => {
        expect(
            backupFact(health('failing'), '2026-11-16T03:00:00Z', now).tested,
        ).toBeNull();
    });
});
