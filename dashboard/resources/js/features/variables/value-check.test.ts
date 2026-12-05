import { describe, expect, it } from 'vitest';
import { stagedVariableEffect, valueWarning } from './value-check';

describe('valueWarning', () => {
    it('accepts clean and empty values', () => {
        expect(valueWarning('')).toBeNull();
        expect(valueWarning('hello world')).toBeNull();
    });

    it('warns about a trailing new line first', () => {
        expect(valueWarning('sk_live_123\n')).toContain('ends with a new line');
        expect(valueWarning('sk_live_123 \r\n')).toContain('new line');
    });

    it('warns about spaces around the value', () => {
        expect(valueWarning(' token')).toContain('starts with a space');
        expect(valueWarning('token ')).toContain('ends with a space');
    });
});

describe('stagedVariableEffect', () => {
    it('says which values need a new build', () => {
        expect(
            stagedVariableEffect({
                exposure: 'runtime',
                browserInlined: false,
            }),
        ).toBe('restarts with the same build');
        expect(
            stagedVariableEffect({ exposure: 'both', browserInlined: false }),
        ).toBe('needs a new build');
        expect(
            stagedVariableEffect({ exposure: 'runtime', browserInlined: true }),
        ).toBe('needs a new build');
    });
});
