import { describe, expect, it } from 'vitest';
import { focusAnchors, focusParam, withoutFocus } from './focus-setting';

describe('focusAnchors', () => {
    it('maps the fields failure fixes name to their rows', () => {
        expect(focusAnchors('startCommand')).toEqual(['start-command']);
        expect(focusAnchors('image')).toEqual(['image']);
        expect(focusAnchors('memory')).toEqual(['replica-size', 'replicas']);
        expect(focusAnchors('placement')).toEqual(['placement']);
        expect(focusAnchors('healthcheck')).toEqual([
            'health-check',
            'health-path',
        ]);
    });

    it('takes an anchor as itself and refuses anything else', () => {
        expect(focusAnchors('health-path')).toEqual(['health-path']);
        expect(focusAnchors('import-env')).toEqual(['import-env']);
        expect(focusAnchors('"]<script>')).toEqual([]);
        expect(focusAnchors('Memory')).toEqual([]);
        expect(focusAnchors('toString')).toEqual([]);
        expect(focusAnchors('')).toEqual([]);
        expect(focusAnchors(null)).toEqual([]);
    });
});

describe('focus in the query', () => {
    it('reads and drops only focus', () => {
        expect(focusParam('?focus=memory&add=X')).toBe('memory');
        expect(focusParam('?add=X')).toBeNull();
        expect(withoutFocus('?focus=memory&add=X')).toBe('?add=X');
        expect(withoutFocus('?focus=memory')).toBe('');
    });
});
