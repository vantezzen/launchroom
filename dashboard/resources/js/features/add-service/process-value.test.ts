import { describe, expect, it } from 'vite-plus/test';
import {
    exampleCommand,
    isProcessComplete,
    newProcess,
    processProblems,
    suggestedSchedule,
} from './process-value';
import { scheduleInput } from '@/features/service-settings/schedule-value';

describe('processProblems', () => {
    const cron = { ...newProcess('cron'), command: 'node cleanup.js' };

    it('asks a cron job for a choice, and takes "runs continuously" as one', () => {
        expect(processProblems(cron).schedule).toBe('Choose when it runs.');
        expect(isProcessComplete({ ...cron, schedule: null })).toBe(true);
        expect(isProcessComplete({ ...cron, schedule: '0 3 * * *' })).toBe(
            true,
        );
        expect(isProcessComplete({ ...cron, schedule: '@daily' })).toBe(true);
        expect(isProcessComplete({ ...cron, schedule: '0 99 * * *' })).toBe(
            false,
        );
    });

    it('never asks a worker for a schedule', () => {
        expect(
            isProcessComplete({
                ...newProcess('worker'),
                command: 'node w.js',
            }),
        ).toBe(true);
    });

    it('names an open quote and an empty command', () => {
        expect(processProblems({ ...cron, command: 'echo "a' }).command).toBe(
            'A quote is not closed.',
        );
        expect(processProblems({ ...cron, command: '  ' }).command).toBe(
            'Enter the command to run.',
        );
    });
});

describe('exampleCommand', () => {
    it('fits the framework, by label or glyph key', () => {
        expect(exampleCommand('cron', 'Laravel')).toBe(
            'php artisan schedule:run',
        );
        expect(exampleCommand('cron', 'Next.js')).toBe(
            exampleCommand('cron', 'nextjs'),
        );
        expect(exampleCommand('cron', 'nextjs')).toBe(
            'node scripts/cleanup.js',
        );
        expect(exampleCommand('worker', 'FastAPI')).toBe('python worker.py');
        expect(exampleCommand('cron', null)).not.toContain('php');
    });
});

it('starts Laravel’s scheduler every minute', () => {
    expect(suggestedSchedule('php artisan schedule:run')).toBe('* * * * *');
    expect(suggestedSchedule('node cleanup.js')).toBe('0 3 * * *');
});

it('sends macros expanded and nothing for "runs continuously"', () => {
    expect(scheduleInput('@daily', 'Europe/Berlin')).toEqual({
        cron: '0 0 * * *',
        timeZone: 'Europe/Berlin',
        timeoutSeconds: null,
        request: null,
    });
    expect(scheduleInput(null)).toBeNull();
});
