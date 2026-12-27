import { describe, expect, it } from 'vitest';
import { previewState } from '@/features/previews/status';
import {
    liveDeploymentStatus,
    notServingSentence,
    statusDetail,
} from '@/features/service-status/live-status';
import type { ServiceStatus } from '@/features/service-status/live-status';
import {
    checkRows,
    holdDescription,
    idleLabel,
    idleShort,
    memoryAmount,
    memoryText,
    modeBlocked,
    unavailable,
    checksOnce,
    readyText,
    stateSummary,
    statusLine,
    statusToken,
    stripSegments,
    turnedOnToast,
    wakesLine,
} from './hibernation';
import type { Eligibility, HibernationStatus } from './hibernation';

const NOW = new Date('2026-11-21T15:00:00');

const status = (
    overrides: Partial<HibernationStatus> = {},
): HibernationStatus => ({
    state: 'asleep',
    since: new Date('2026-11-21T14:02:00').toISOString(),
    partial: false,
    server: 'fra-1',
    freedMb: 182,
    hibernatesAt: null,
    lastActivityAt: null,
    hold: null,
    holdText: null,
    lastWake: null,
    refusedNeedMb: null,
    refusedAvailableMb: null,
    history: [],
    wakesToday: 0,
    averageReadyMs: null,
    ...overrides,
});

const eligibility = (overrides: Partial<Eligibility> = {}): Eligibility => ({
    offered: true,
    general: null,
    startMs: 400,
    scheduler: null,
    modes: [
        { mode: 'hold', available: true, reason: null, note: null },
        { mode: 'wake_screen', available: true, reason: null, note: null },
    ],
    warnings: [],
    monitorHint: null,
    checks: [
        {
            kind: 'domain',
            ok: true,
            text: 'Requests arrive at web.example.com.',
            reason: null,
        },
        {
            kind: 'server',
            ok: true,
            text: 'Runs on fra-1, the server that receives its requests.',
            reason: null,
        },
        {
            kind: 'network',
            ok: true,
            text: 'Nothing connects to web over the private network.',
            reason: null,
        },
    ],
    ...overrides,
});

describe('words', () => {
    it('names idle times like the server does', () => {
        expect(idleLabel(30)).toBe('30 minutes');
        expect(idleLabel(60)).toBe('1 hour');
        expect(idleLabel(1440)).toBe('24 hours');
        expect(idleShort(5)).toBe('5 min');
        expect(idleShort(180)).toBe('3 h');
    });

    it('rounds memory to 10 MB, and to 100 MB above 1 GB', () => {
        expect(memoryAmount(182)).toBe('180 MB');
        expect(memoryAmount(3)).toBe('10 MB');
        expect(memoryAmount(1230)).toBe('1.2 GB');
        expect(memoryAmount(1024)).toBe('1 GB');
        expect(memoryText(420)).toBe('about 420 MB');
    });

    it('says how long a start took', () => {
        expect(readyText(412)).toBe('0.4 s');
        expect(readyText(30)).toBe('0.1 s');
        expect(readyText(12_400)).toBe('12 s');
        expect(readyText(180_000)).toBe('3 min');
    });

    it('words the toast and the hold mode', () => {
        expect(turnedOnToast('web', 30)).toBe(
            'Hibernation is on. web hibernates after 30 minutes without requests.',
        );
        expect(holdDescription('web', 400)).toBe(
            'Every request waits until web is up, about 0.4 s.',
        );
        expect(holdDescription('web', null)).toContain('Not measured yet');
    });
});

describe('status line', () => {
    it('adds the last wake when it was ready', () => {
        const line = statusLine(
            30,
            status({
                state: 'awake',
                lastWake: {
                    at: new Date(NOW.getTime() - 3 * 3_600_000).toISOString(),
                    trigger: 'request',
                    outcome: 'ready',
                    readyMs: 400,
                },
            }),
            NOW.getTime(),
        );

        expect(line).toBe(
            'Hibernates after 30 minutes without requests. Last woke 3 hours ago, ready in 0.4 s.',
        );
    });

    it('leaves out a wake that was refused', () => {
        expect(
            statusLine(
                60,
                status({
                    lastWake: {
                        at: NOW.toISOString(),
                        trigger: 'request',
                        outcome: 'refused',
                        readyMs: null,
                    },
                }),
            ),
        ).toBe('Hibernates after 1 hour without requests.');
    });

    it('summarises the state with its word and cue', () => {
        const asleep = stateSummary(status(), 'web', NOW);
        expect(asleep).toMatchObject({
            word: 'Hibernating',
            tone: 'idle',
            moon: true,
        });
        expect(asleep.line).toBe('Since 14:02. Frees about 180 MB on fra-1.');

        const refused = stateSummary(
            status({ refusedNeedMb: 420, refusedAvailableMb: 90 }),
            'web',
            NOW,
        );
        expect(refused.word).toBe('Can’t wake');
        expect(refused.line).toBe(
            'Not enough free memory: web needs about 420 MB, the server has 90 MB.',
        );

        expect(
            stateSummary(
                status({ state: 'awake', holdText: 'web is being deployed.' }),
                'web',
                NOW,
            ).line,
        ).toBe('web is being deployed.');
        expect(stateSummary(status({ state: 'waking' }), 'web', NOW).tone).toBe(
            'progress',
        );
    });

    it('counts the wakes of today', () => {
        expect(wakesLine(status())).toBeNull();
        expect(wakesLine(status({ wakesToday: 1, averageReadyMs: 400 }))).toBe(
            'Woke once today, ready in 0.4 s on average.',
        );
        expect(wakesLine(status({ wakesToday: 4 }))).toBe(
            'Woke 4 times today.',
        );
    });
});

describe('strip', () => {
    it('turns spans into percentages of the window', () => {
        const segments = stripSegments([
            {
                from: '2026-11-20T15:00:00Z',
                to: '2026-11-21T03:00:00Z',
                asleep: false,
            },
            {
                from: '2026-11-21T03:00:00Z',
                to: '2026-11-21T15:00:00Z',
                asleep: true,
            },
        ]);

        expect(segments).toHaveLength(2);
        expect(segments[0]).toMatchObject({
            left: 0,
            width: 50,
            asleep: false,
        });
        expect(segments[1]).toMatchObject({
            left: 50,
            width: 50,
            asleep: true,
        });
        expect(stripSegments([])).toEqual([]);
    });
});

describe('checks', () => {
    it('lists every check in order with start time and scheduled jobs', () => {
        const rows = checkRows(eligibility(), 'wake_screen');

        expect(rows.map((row) => row.key)).toEqual([
            'domain',
            'server',
            'network',
            'start',
            'scheduler',
        ]);
        expect(rows.every((row) => row.state === 'ok')).toBe(true);
        expect(rows[3].text).toBe('Ready about 0.4 s after a start.');
    });

    it('blocks a slow start for the mode that can’t wait, with its fix', () => {
        const slow = eligibility({
            startMs: 34_000,
            modes: [
                {
                    mode: 'hold',
                    available: false,
                    reason: 'web took 34 s to pass its health check after a recent start.',
                    note: null,
                },
                {
                    mode: 'wake_screen',
                    available: true,
                    reason: null,
                    note: 'Visitors see the wake screen for about 34 s.',
                },
            ],
        });

        expect(checkRows(slow, 'hold')[3]).toMatchObject({
            state: 'blocked',
            fix: 'health_check',
        });
        expect(checkRows(slow, 'wake_screen')[3]).toMatchObject({
            state: 'warning',
            text: 'Visitors see the wake screen for about 34 s.',
        });
        expect(modeBlocked(slow, 'hold')).toContain('34 s');
        expect(modeBlocked(slow, 'wake_screen')).toBeNull();
        expect(modeBlocked(slow, 'off')).toBeNull();
    });

    it('asks for the scheduler confirmation and shows who gave it', () => {
        const scheduler = {
            libraries: [{ library: 'node-cron', source: 'package.json' }],
            text: 'web runs scheduled jobs in its own process (node-cron in package.json). They don’t run while it hibernates.',
            acknowledged: false,
            acknowledgedBy: null,
        };

        expect(checkRows(eligibility({ scheduler }), 'hold')[4]).toMatchObject({
            state: 'blocked',
            fix: 'confirm',
        });
        expect(
            checkRows(
                eligibility({
                    scheduler: {
                        ...scheduler,
                        acknowledged: true,
                        acknowledgedBy: 'mara',
                    },
                }),
                'hold',
            )[4].text,
        ).toContain('Confirmed by mara');
    });

    it('marks an unknown server and adds warnings and the monitor hint', () => {
        const rows = checkRows(
            eligibility({
                startMs: null,
                checks: [
                    {
                        kind: 'domain',
                        ok: false,
                        text: 'Add a domain.',
                        reason: {
                            code: 'no_domain',
                            text: 'Add a domain.',
                            fix: 'domains',
                        },
                    },
                    {
                        kind: 'server',
                        ok: null,
                        text: 'Checked once web runs on a server.',
                        reason: null,
                    },
                ],
                warnings: [
                    'web keeps its files in a volume. They stay while it hibernates.',
                ],
                monitorHint:
                    'An uptime monitor on / keeps web awake. Point it at a health path such as /up.',
            }),
            'off',
        );

        expect(rows[0]).toMatchObject({ state: 'blocked', fix: 'domains' });
        expect(rows[1].state).toBe('unknown');
        expect(rows.find((row) => row.key === 'start')?.state).toBe('unknown');
        expect(rows.at(-2)).toMatchObject({ state: 'warning', label: 'Files' });
        expect(rows.at(-1)).toMatchObject({
            state: 'info',
            label: 'Uptime monitors',
        });
    });
});

describe('unavailable, said once', () => {
    const consumer = eligibility({
        general: {
            code: 'private_consumers',
            text: 'worker connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.',
            fix: 'canvas',
        },
        checks: [
            {
                kind: 'network',
                ok: false,
                text: 'worker connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.',
                reason: {
                    code: 'private_consumers',
                    text: 'worker connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.',
                    fix: 'canvas',
                },
            },
        ],
    });

    it('puts a short reason on the cards and the long one behind Why?', () => {
        const reason = unavailable(consumer, 'hold', 'web');

        expect(reason?.headline).toBe(
            'Not available: another service talks to it directly.',
        );
        expect(reason?.explanation).toContain('through its domain');
        expect(reason?.explanation).toContain('WEB_URL');
        expect(reason?.fix).toBe('canvas');
        expect(unavailable(consumer, 'off', 'web')).toBeNull();
        expect(unavailable(eligibility(), 'hold', 'web')).toBeNull();
    });

    it('names a slow start for the mode that can’t wait', () => {
        const slow = eligibility({
            modes: [
                {
                    mode: 'hold',
                    available: false,
                    reason: 'web took 34 s to pass its health check.',
                    note: null,
                },
                {
                    mode: 'wake_screen',
                    available: true,
                    reason: null,
                    note: null,
                },
            ],
        });

        expect(unavailable(slow, 'hold', 'web')).toMatchObject({
            headline: 'Not available: it takes too long to start.',
            fix: 'health_check',
        });
        expect(unavailable(slow, 'wake_screen', 'web')).toBeNull();
    });

    it('shortens the blocking check row instead of repeating it', () => {
        const shown = unavailable(consumer, 'hold', 'web');
        const rows = checksOnce(checkRows(consumer, 'off'), consumer, shown);
        const network = rows.find((row) => row.key === 'network');

        expect(network).toMatchObject({
            state: 'blocked',
            text: 'Another service talks to it directly.',
            fix: 'canvas',
        });
        expect(checksOnce(checkRows(consumer, 'off'), consumer, null)).toEqual(
            checkRows(consumer, 'off'),
        );
    });
});

describe('service status', () => {
    const hibernating: ServiceStatus = {
        state: 'idle',
        reason: 'hibernating',
        label: 'Hibernating',
        since: new Date('2026-11-21T14:02:00').toISOString(),
        deploymentId: 'dpl_live',
        detail: null,
        cause: null,
        remedy: null,
        storageId: null,
    };

    it('says since when it hibernates, not how long ago', () => {
        expect(statusDetail(hibernating, NOW.getTime())).toBe('since 14:02');
    });

    it('shows hibernation on the live deployment', () => {
        expect(liveDeploymentStatus(hibernating)).toBe(hibernating);
        expect(notServingSentence(hibernating, NOW.getTime())).toBe(
            'Live deployment, hibernating since 14:02. Wakes on the next request.',
        );
        expect(
            notServingSentence({
                ...hibernating,
                reason: 'waking',
                label: 'Waking up',
                state: 'progress',
            }),
        ).toBe('Live deployment, waking up.');
        expect(
            liveDeploymentStatus({
                ...hibernating,
                reason: 'live',
                state: 'active',
                label: 'Live',
            }),
        ).toBeNull();
    });

    it('says woke for a minute after a wake', () => {
        expect(
            statusDetail(
                {
                    ...hibernating,
                    reason: 'live',
                    state: 'active',
                    label: 'Live',
                    cause: 'woke',
                    since: new Date(NOW.getTime() - 3000).toISOString(),
                },
                NOW.getTime(),
            ),
        ).toBe('woke 3s ago');
    });
});

describe('preview status', () => {
    const group = (
        overrides: Partial<App.Data.Previews.PreviewHibernationData> = {},
    ) => ({
        state: 'asleep' as const,
        since: NOW.toISOString(),
        freedMb: 400,
        refused: false,
        wakeUrl: '/wake',
        ...overrides,
    });

    it('says Hibernating with the moon while a running preview sleeps', () => {
        expect(previewState('running', 'live', group())).toEqual({
            state: 'idle',
            label: 'Hibernating',
            cue: 'moon',
        });
        expect(
            previewState('running', 'live', group({ state: 'waking' })),
        ).toEqual({ state: 'progress', label: 'Waking up' });
        expect(
            previewState('running', 'live', group({ refused: true })),
        ).toEqual({ state: 'warning', label: 'Can’t wake' });
        expect(
            previewState('running', 'live', group({ state: 'awake' })),
        ).toEqual({ state: 'active', label: 'Live' });
        expect(previewState('running', 'failed', group())).toEqual({
            state: 'failed',
            label: 'Deploy failed',
        });
    });
});

describe('statusToken', () => {
    it('changes when the live status says something new', () => {
        const live: ServiceStatus = {
            state: 'active',
            reason: 'live',
            label: 'Live',
            since: '2026-11-21T12:00:00Z',
            deploymentId: null,
            detail: null,
            cause: null,
            remedy: null,
            storageId: null,
        };
        const asleep: ServiceStatus = {
            ...live,
            state: 'idle',
            reason: 'hibernating',
            since: '2026-11-21T12:29:00Z',
        };

        expect(statusToken(live)).not.toBe(statusToken(asleep));
        expect(statusToken({ ...live, label: 'Live 3m' })).toBe(
            statusToken(live),
        );
        expect(statusToken(null)).toBe('|');
    });
});
