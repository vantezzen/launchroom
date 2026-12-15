import { expect, test } from 'vite-plus/test';
import { historyKey, looksSecret } from './history';

test('commands that look like they carry a secret are never kept', () => {
    for (const secret of [
        'psql postgres://app:hunter2@db/app',
        'mysql -uroot -phunter2 app',
        'mysql --password=hunter2',
        'curl -H "Authorization: Bearer abc" https://x',
        'FOO_TOKEN=abc ./script',
        'AWS_SECRET_ACCESS_KEY=abc aws s3 ls',
        'env API_KEY=abc node x.js',
        'curl -u admin:hunter2 https://x',
        'curl --user=admin:hunter2 https://x',
        'PGPASSWORD=abc psql',
    ]) {
        expect(looksSecret(secret)).toBe(true);
    }

    for (const plain of [
        'php artisan migrate --force',
        'node scripts/seed.js',
        'curl https://example.com/health',
        'ls -la /app',
        'python manage.py shell -c "print(1)"',
    ]) {
        expect(looksSecret(plain)).toBe(false);
    }
});

test('each account has its own key, without the address in it', () => {
    expect(historyKey('ada@example.com')).not.toBe(
        historyKey('grace@example.com'),
    );
    expect(historyKey('ada@example.com')).not.toContain('ada');
    expect(historyKey('ada@example.com')).toMatch(
        /^launchroom\.commands\.history\./,
    );
});
