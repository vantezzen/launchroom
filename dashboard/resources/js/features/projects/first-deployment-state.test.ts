import { beforeEach, describe, expect, test } from 'vite-plus/test';
import {
    progressClosed,
    rememberProgressClosed,
    serviceState,
    stepPosition,
} from './first-deployment-state';

type Step = App.Data.Instance.FirstAppStepData;

const steps = (...statuses: Step['status'][]): Step[] =>
    statuses.map((status, index) => ({
        label: `Step ${index}`,
        status,
        startedAt: null,
        finishedAt: null,
    }));

describe('stepPosition', () => {
    test('counts the running step', () => {
        expect(
            stepPosition(steps('running', 'pending', 'pending', 'pending')),
        ).toBe('Step 1 of 4');
        expect(
            stepPosition(steps('skipped', 'succeeded', 'running', 'pending')),
        ).toBe('Step 3 of 4');
    });

    test('stays within the steps once all are done', () => {
        expect(stepPosition(steps('succeeded', 'succeeded'))).toBe(
            'Step 2 of 2',
        );
    });
});

test('a service says its step, or that it waits', () => {
    const service = {
        id: 'svc_api',
        name: 'api',
        logo: 'docker',
        deploymentId: 'dpl_1',
        state: 'deploying' as const,
        step: null,
    };

    expect(serviceState(service)).toBe('Waiting');
    expect(serviceState({ ...service, step: 'Build' })).toBe('Build');
    expect(serviceState({ ...service, state: 'live' })).toBe('Live');
});

describe('closing the progress', () => {
    beforeEach(() => {
        const store = new Map<string, string>();
        Object.defineProperty(globalThis, 'sessionStorage', {
            configurable: true,
            value: {
                getItem: (key: string) => store.get(key) ?? null,
                setItem: (key: string, value: string) => store.set(key, value),
                removeItem: (key: string) => store.delete(key),
            },
        });
    });

    test('holds for its environment until it is cleared', () => {
        rememberProgressClosed('env_1', true);
        expect(progressClosed('env_1')).toBe(true);
        expect(progressClosed('env_2')).toBe(false);
        rememberProgressClosed('env_1', false);
        expect(progressClosed('env_1')).toBe(false);
    });
});
