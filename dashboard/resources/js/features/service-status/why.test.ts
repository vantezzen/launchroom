import { describe, expect, it } from 'vitest';
import { serviceWhy } from './why';

const NOW = Date.parse('2026-11-21T12:00:00Z');

function status(
    reason: App.Enums.NodeStatusReason,
    cause: string | null = null,
    state: App.Enums.StatusTone = 'warning',
): App.Data.Canvas.NodeStatusData {
    return {
        state,
        reason,
        label: reason,
        since: '2026-11-21T10:00:00Z',
        deploymentId: 'dpl_1',
        detail: null,
        cause,
        remedy: null,
        storageId: null,
    };
}

describe('serviceWhy', () => {
    it('says what is wrong with the storage it waits for', () => {
        const why = serviceWhy(
            {
                ...status('waiting_for_storage', 'it isn’t connected'),
                detail: 'data-disk isn’t connected to server-1.',
            },
            'postgres',
            NOW,
        );

        expect(why?.title).toBe('postgres waits for its storage');
        expect(why?.sentence).toContain('data-disk');
    });

    it('says that a running service can’t use its storage', () => {
        const why = serviceWhy(
            {
                ...status('running', 'nas doesn’t answer', 'warning'),
                storageId: 'sto_1',
            },
            'postgres',
            NOW,
        );

        expect(why?.title).toBe('postgres can’t use its data');
        expect(why?.sentence).toContain('nas doesn’t answer');
        expect(
            serviceWhy(status('running', null, 'active'), 'postgres', NOW),
        ).toBeNull();
    });

    it('says a crash in a sentence with what to do', () => {
        const why = serviceWhy(
            status('crashed', 'ran out of memory', 'failed'),
            'web',
            NOW,
        );

        expect(why?.title).toBe('web crashed');
        expect(why?.sentence).toContain('ran out of memory');
        expect(why?.sentence).toContain('Restart it');
        expect(why?.server).toBe(false);
    });

    it('names the server that never started it', () => {
        const why = serviceWhy(
            status('not_running', 'sent to fra-1'),
            'web',
            NOW,
        );

        expect(why?.title).toBe('fra-1 hasn’t started web');
        expect(why?.server).toBe(true);
    });

    it('says a clean exit plainly', () => {
        expect(
            serviceWhy(status('not_running', 'exited'), 'web', NOW)?.title,
        ).toBe('web stopped by itself');
    });

    it('points server problems at the servers', () => {
        const why = serviceWhy(
            status('server_down', 'fra-1 is offline', 'failed'),
            'web',
            NOW,
        );

        expect(why?.sentence).toBe(
            'fra-1 is offline, so web isn’t running. It starts again when the server is back.',
        );
        expect(why?.server).toBe(true);
    });

    it('leaves failed deploys and healthy services to others', () => {
        expect(serviceWhy(status('last_deploy_failed'), 'web', NOW)).toBeNull();
        expect(
            serviceWhy(status('live', null, 'active'), 'web', NOW),
        ).toBeNull();
    });
});
