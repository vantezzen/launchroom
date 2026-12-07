<?php

declare(strict_types=1);

use App\Data\Imports\ImportItemState;
use App\Support\Imports\CopyEstimate;

test('the estimate is the first copy as measured', function (array $state, ?string $sentence): void {
    expect(CopyEstimate::sentence(ImportItemState::from($state)))->toBe($sentence);
})->with([
    'nothing measured' => [['firstCopyBytes' => 10], null],
    'size and rows' => [['firstCopyMs' => 361_000, 'firstCopyBytes' => 4_509_715_660, 'firstCopyRows' => 1_312_000], 'The first copy took 6 min for 4.2 GB (1.3 million rows), so the final copy takes about as long.'],
    'small' => [['firstCopyMs' => 4_200, 'firstCopyBytes' => 9_500_000, 'firstCopyRows' => 1], 'The first copy took under a minute for 9.1 MB (1 row), so the final copy takes about as long.'],
    'keys only' => [['firstCopyMs' => 120_000, 'firstCopyKeys' => 840], 'The first copy took 2 min for 840 keys, so the final copy takes about as long.'],
    'hours' => [['firstCopyMs' => 80 * 60_000, 'firstCopyBytes' => 0], 'The first copy took 1 h 20 min, so the final copy takes about as long.'],
]);

test('durations read like a person would say them', function (int $ms, string $text): void {
    expect(CopyEstimate::duration($ms))->toBe($text);
})->with([
    [59_999, 'under a minute'],
    [90_000, '2 min'],
    [3_600_000, '1 h'],
    [7_500_000, '2 h 5 min'],
]);
