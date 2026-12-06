<?php

declare(strict_types=1);

use App\Data\Services\CronRequest;
use App\Data\Services\CronRequestHeader;
use App\Support\Cron\CronRequestRules;

// Request-path crons (D139): the rules launchroomd enforces on NodeState.cronRequests.

test('a path is an absolute path on the app with an optional query', function (string $path, ?string $problem): void {
    expect(CronRequestRules::pathError($path))->toBe($problem);
})->with([
    'plain' => ['/api/cron', null],
    'query' => ['/api/cron?job=cleanup&force=1', null],
    'encoded' => ['/api/cron/a%20b', null],
    'relative' => ['api/cron', 'Start the path with /, for example /api/cron.'],
    'empty' => ['', 'Start the path with /, for example /api/cron.'],
    'scheme-relative' => ['//evil.example/x', 'Use a path on the app, starting with a single /.'],
    'url' => ['https://evil.example/', 'Start the path with /, for example /api/cron.'],
    'space' => ['/a b', 'Use letters, digits and - . _ ~ ! $ & \' ( ) * + , ; = : @ % / ? only. Encode other characters, such as a space as %20.'],
    'fragment' => ['/a#b', 'Use letters, digits and - . _ ~ ! $ & \' ( ) * + , ; = : @ % / ? only. Encode other characters, such as a space as %20.'],
    'bad escape' => ['/a%zz', 'A % starts an encoded character, such as %20.'],
]);

test('headers: grammar, the ones launchroom sets itself, one line, variables as ${NAME}', function (): void {
    $errors = CronRequestRules::errors(new CronRequest('/x', headers: [
        new CronRequestHeader('Authorization', 'Bearer ${CRON_SECRET}'),
        new CronRequestHeader('Host', 'example.com'),
        new CronRequestHeader('X Bad', 'v'),
        new CronRequestHeader('X-Two', "a\nb"),
        new CronRequestHeader('X-Ref', '${not valid'),
        new CronRequestHeader('authorization', 'again'),
    ]));

    expect($errors)->toBe([
        'headers.1.name' => 'launchroom sets Host itself.',
        'headers.2.name' => 'Use letters, digits and -, such as X-Cron-Key.',
        'headers.3.value' => 'A header value is one line.',
        'headers.4.value' => 'Write variables as ${NAME}, such as ${CRON_SECRET}.',
        'headers.5.name' => 'authorization is already in the list.',
    ]);
});

test('at most 16 headers', function (): void {
    $headers = array_map(static fn (int $i): CronRequestHeader => new CronRequestHeader("X-H{$i}", 'v'), range(1, 17));

    expect(CronRequestRules::errors(new CronRequest('/x', headers: $headers)))->toHaveKey('headers');
});

test('values get the cron’s variables; a missing one is empty, a line break leaves it out', function (): void {
    expect(CronRequestRules::resolve('Bearer ${CRON_SECRET}', ['CRON_SECRET' => 's3cret']))->toBe('Bearer s3cret')
        ->and(CronRequestRules::resolve('Bearer ${CRON_SECRET}', []))->toBe('Bearer ')
        ->and(CronRequestRules::resolve('${A}-${B}', ['A' => '1', 'B' => '2']))->toBe('1-2')
        ->and(CronRequestRules::resolve('${A}', ['A' => "x\r\ny"]))->toBeNull()
        ->and(CronRequestRules::references('Bearer ${CRON_SECRET} ${CRON_SECRET} ${X}'))->toBe(['CRON_SECRET', 'X']);
});

test('the Vercel convention is recognised and labelled', function (): void {
    $request = new CronRequest('/api/cron', headers: [new CronRequestHeader(CronRequest::BEARER_SECRET_HEADER, CronRequest::BEARER_SECRET_VALUE)]);

    expect($request->sendsCronSecret())->toBeTrue()
        ->and($request->label())->toBe('GET /api/cron')
        ->and(new CronRequest('/api/cron')->sendsCronSecret())->toBeFalse();
});
