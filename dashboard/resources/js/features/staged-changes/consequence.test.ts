import { expect, test } from 'vite-plus/test';
import { stagedConsequence } from './consequence';

const group = (name: string, effect: App.Enums.ChangeEffect) => ({
    name,
    slug: name,
    effect,
});
const web = { name: 'web', consequence: 'will restart' };

test('a single service says what happens to it', () => {
    expect(stagedConsequence(web, [])).toBe('web will restart');
});

test('every service that restarts is named', () => {
    expect(
        stagedConsequence(web, [
            group('api', 'restart'),
            group('queue', 'restart'),
        ]),
    ).toBe('web, api and queue will restart');
});

test('different effects are told apart, harmless ones left out', () => {
    expect(
        stagedConsequence({ name: 'web', consequence: 'changes routing' }, [
            group('api', 'restart'),
            group('docs', 'route'),
            group('site', 'rebuild'),
        ]),
    ).toBe('web changes routing, api will restart, site will rebuild');
});
