<?php

declare(strict_types=1);

use App\Support\Logs\HealthCheckLine;

test('health check lines are the ones that name launchroom\'s user agent', function (string $text, bool $matches): void {
    expect(HealthCheckLine::matches($text))->toBe($matches);
})->with([
    ['10.0.0.1 - - "GET /health HTTP/1.1" 200 2 "-" "launchroom-health/1"', true],
    ['{"ua":"launchroom-health/2"}', true],
    ['GET /health 200', false],
    ['launchroom-healthy', false],
]);
