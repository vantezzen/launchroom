import { expect, test } from 'vite-plus/test';
import { botCheckLine } from './bot-check-line';

const none = {
    challenged: 0,
    passed: 0,
    failed: 0,
    crawler: 0,
    detected: 0,
    domains: 0,
};

test('bot protection line (D158)', () => {
    expect(botCheckLine(none, 'last 7 days')).toBeNull();
    expect(botCheckLine({ ...none, domains: 2 }, 'last 7 days')).toBe(
        'Bot protection covers 2 domains. No visitor saw the check in the last 7 days.',
    );
    expect(
        botCheckLine(
            {
                ...none,
                domains: 1,
                challenged: 1204,
                passed: 1150,
                failed: 12,
                crawler: 310,
            },
            'last 7 days',
        ),
    ).toBe(
        'Bot protection covers 1 domain: 1,204 challenged, 1,150 passed, 12 failed and 310 search engine visits in the last 7 days.',
    );
    expect(
        botCheckLine({ ...none, domains: 1, detected: 1204 }, 'last 7 days'),
    ).toBe(
        'Bot protection covers 1 domain: in log only it would have shown the check 1,204 times in the last 7 days.',
    );
    expect(
        botCheckLine(
            { ...none, domains: 2, challenged: 3, detected: 1 },
            'last 24 hours',
        ),
    ).toBe(
        'Bot protection covers 2 domains: 3 challenged, and in log only would have shown the check once in the last 24 hours.',
    );
});
