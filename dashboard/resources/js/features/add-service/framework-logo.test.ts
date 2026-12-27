import { expect, test } from 'vite-plus/test';
import { frameworkLogo } from './framework-logo';

test.each([
    ['Laravel', 'laravel'],
    ['Laravel Rust', 'rust'],
    ['Laravel Go', 'go'],
    ['laravel-go', 'go'],
])('%s shows the %s mark', (framework, logo) => {
    expect(frameworkLogo(framework, null)).toBe(logo);
});
