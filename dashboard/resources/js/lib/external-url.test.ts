import { expect, test } from 'vite-plus/test';
import { httpUrl } from './external-url';

test('only http(s) links pass', () => {
    expect(httpUrl('https://git.example.com/acme/web/pulls/3')).toBe(
        'https://git.example.com/acme/web/pulls/3',
    );
    expect(httpUrl('http://git.lan/acme/web/-/merge_requests/1')).toBe(
        'http://git.lan/acme/web/-/merge_requests/1',
    );

    for (const bad of [
        'javascript:alert(1)',
        ' JavaScript:alert(1)',
        'data:text/html,<script>alert(1)</script>',
        'vbscript:x',
        '/relative',
        '',
        null,
        undefined,
    ]) {
        expect(httpUrl(bad)).toBeNull();
    }
});
