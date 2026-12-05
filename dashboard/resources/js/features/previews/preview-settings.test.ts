import { describe, expect, test } from 'vitest';
import {
    advancedSummary,
    fromHibernateValue,
    hibernateValue,
    NEVER,
    providerName,
} from './preview-settings';

const environment = (id: string, name: string) =>
    ({ id, name }) as App.Data.Canvas.EnvironmentData;

const settings = {
    baseOptions: [
        environment('env_prod', 'production'),
        environment('env_stg', 'staging'),
    ],
    effectiveBaseId: 'env_prod',
    services: [] as App.Data.Previews.PreviewServiceData[],
};

const values = {
    baseEnvironmentId: null,
    maxConcurrent: 3,
    expiryDays: 7,
    forkPolicy: 'off' as const,
    allowProductionClone: false,
};

describe('advancedSummary', () => {
    test('says what Advanced holds with the defaults', () => {
        expect(advancedSummary(values, settings)).toBe(
            'Copied from production, 3 at once, removed after 7 days without commits, no previews for forks',
        );
    });

    test('follows the chosen base, expiry, forks and databases', () => {
        expect(
            advancedSummary(
                {
                    ...values,
                    baseEnvironmentId: 'env_stg',
                    expiryDays: 0,
                    forkPolicy: 'approval',
                    allowProductionClone: true,
                },
                {
                    ...settings,
                    services: [
                        { strategy: 'clone' },
                        { strategy: 'new_empty' },
                    ] as App.Data.Previews.PreviewServiceData[],
                },
            ),
        ).toBe(
            'Copied from staging, 3 at once, kept until the pull request closes, forks after your approval, 1 database copied or shared, production data allowed',
        );
    });

    test('databases that all start empty say so', () => {
        expect(
            advancedSummary(values, {
                ...settings,
                services: [
                    { strategy: 'new_empty' },
                ] as App.Data.Previews.PreviewServiceData[],
            }),
        ).toContain('databases start empty');
    });
});

describe('hibernate after', () => {
    test('one select holds the switch and the time', () => {
        expect(hibernateValue(true, 30)).toBe('30');
        expect(hibernateValue(false, 30)).toBe(NEVER);
        expect(fromHibernateValue('60', 30)).toEqual({
            hibernation: true,
            hibernationIdleMinutes: 60,
        });
        expect(fromHibernateValue(NEVER, 30)).toEqual({
            hibernation: false,
            hibernationIdleMinutes: 30,
        });
    });
});

test('provider names', () => {
    expect(providerName('gitlab')).toBe('GitLab');
    expect(providerName(null)).toBeNull();
    expect(providerName(undefined)).toBeNull();
});
