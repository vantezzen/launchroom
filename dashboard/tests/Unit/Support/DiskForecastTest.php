<?php

declare(strict_types=1);

use App\Data\Servers\DiskForecastData;
use App\Support\Servers\DiskForecast;

/**
 * @param  list<int>  $growthGb  per 6-hour step, newest first
 * @return array<int, array{used: int, total: int}>
 */
function diskPoints(int $usedGb, array $growthGb, int $totalGb = 200): array
{
    $points = [['used' => $usedGb * 1024, 'total' => $totalGb * 1024]];

    foreach ($growthGb as $i => $gb) {
        $points[] = ['used' => $points[$i]['used'] - $gb * 1024, 'total' => $totalGb * 1024];
    }

    return $points;
}

test('steady growth warns once a week or less is left', function (): void {
    $forecast = DiskForecast::from(diskPoints(140, [5, 5, 5, 5, 5, 5, 5, 5]));
    expect($forecast)->toBeInstanceOf(DiskForecastData::class)
        ->and($forecast?->perDayMb)->toBe(20 * 1024)
        ->and($forecast?->daysLeft)->toBe(3.0)
        ->and($forecast?->when())->toBe('in about 3 days')
        ->and($forecast?->sentence())->toBe('It grew by about 20 GB a day recently and has 60 GB left.')
        // Growth in the daytime only.
        ->and(DiskForecast::from(diskPoints(180, [5, 5, 0, 0, 5, 5, 0, 0])))->toBeNull()
        ->and(DiskForecast::from(diskPoints(180, [5, 5, 1, 1, 5, 5, 1, 1]))?->perDayMb)->toBe(4 * 1024);
});

test('it stays quiet when the growth isn’t a trend', function (array $points): void {
    expect(DiskForecast::from($points))->toBeNull();
})->with([
    'one import' => fn (): array => diskPoints(180, [1, 0, 60, 0, 0, 0, 0, 0]),
    'less than a day of history' => fn (): array => diskPoints(180, [5, 5, 5]),
    'under half full' => fn (): array => diskPoints(90, [10, 10, 10, 10, 10]),
    'more than a week left' => fn (): array => diskPoints(110, [2, 2, 2, 2, 2, 2]),
    'under 1 GB a day' => fn (): array => diskPoints(199, [0, 0, 0, 0, 0, 0]),
    'it stopped growing' => fn (): array => diskPoints(180, [0, 5, 5, 5, 5, 5]),
    'no samples' => fn (): array => [],
    'the disk was made larger' => fn (): array => [...diskPoints(120, [5, 5]), 3 => ['used' => 99 * 1024, 'total' => 100 * 1024], 4 => ['used' => 90 * 1024, 'total' => 100 * 1024]],
]);

test('a warning that is on stays until ten days are left', function (): void {
    $points = diskPoints(120, [0, 2, 2, 3, 2, 2, 2, 2]);
    expect(DiskForecast::from($points))->toBeNull()
        ->and(DiskForecast::from($points, warned: true)?->daysLeft)->toBe(10.0);
});

test('a full disk is full in less than a day', function (): void {
    expect(DiskForecast::from(diskPoints(200, [5, 5, 5, 5]))?->when())->toBe('in less than a day');
});
