import { describe, expect, it } from 'vite-plus/test';
import { withoutLeftOut } from '@/features/moves/shape';
import { sampleMove } from '@/features/design-gallery/handover-states';
import { handoverWords, stepOf } from './handover-panel';

describe('a move to another server without a copy', () => {
    it('never says a disk can be detached before the server let go of it', () => {
        for (const phase of ['preparing', 'stopping', 'releasing'] as const) {
            expect(handoverWords({ ...sampleMove, phase }).line).not.toContain(
                'safe to detach',
            );
        }

        expect(handoverWords(sampleMove).line).toContain('safe to detach');
        // Nobody asked a server that is off.
        expect(
            handoverWords({ ...sampleMove, sourceOff: true }).line,
        ).not.toContain('safe');
    });

    it('asks nobody to carry a disk for a service on shared storage', () => {
        const move = { ...sampleMove, scope: 'service' as const };

        for (const phase of ['releasing', 'checking', 'starting'] as const) {
            expect(handoverWords({ ...move, phase }).line).not.toMatch(
                /[Dd]etach|attach/,
            );
        }

        expect(stepOf('releasing', false)).toBe(1);
        expect(stepOf('ended', false)).toBe(3);
    });

    it('asks instead of waiting when the old server went away', () => {
        const words = handoverWords({
            ...sampleMove,
            phase: 'releasing',
            asksOff: true,
        });

        expect(words.state).toBe('warning');
        expect(words.line).toContain('doesn’t answer');
    });

    it('shows the error first', () => {
        expect(
            handoverWords({ ...sampleMove, error: 'uploads is missing.' }),
        ).toMatchObject({ state: 'failed', line: 'uploads is missing.' });
    });
});

it('lists a service that comes with its disk neither as copied nor as left out', () => {
    const item = { volumes: ['vol_1'], kind: 'files', expectedBytes: 5 };
    const plan = { items: [item], leftOut: [] };
    const result = withoutLeftOut(plan as never, { vol_1: 'bring' });

    expect(result.items).toEqual([]);
    expect(result.leftOut).toEqual([]);
    expect(result.copyBytes).toBe(0);
});
