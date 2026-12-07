<?php

declare(strict_types=1);

use App\Queries\Imports\ImportCopyProgress;

/*
| A copy that moves its bytes twice (a parallel dump then the restore, a
| download then the restore, D145) reports numbered stages on one total:
| the import's transfer bar goes on from where the first stage left it
| instead of starting at 0 again.
*/

function progressLines(array ...$json): array
{
    return array_map(static fn (array $line): array => ['time' => '2026-12-07T12:00:00Z', 'stream' => 'system', 'text' => '::progress:: '.json_encode(['v' => 1, 'op' => 'import', ...$line], JSON_THROW_ON_ERROR)], $json);
}

it('keeps the bar moving forward across a dump and its restore', function (): void {
    $dumped = ImportCopyProgress::parse(progressLines(['phase' => 'dumping', 'bytes' => 800, 'totalBytes' => 1000, 'stage' => 1, 'stages' => 2]));
    $restoreStarts = ImportCopyProgress::parse(progressLines(['phase' => 'restoring', 'bytes' => 0, 'totalBytes' => 1000, 'stage' => 2, 'stages' => 2]));
    $restored = ImportCopyProgress::parse(progressLines(['phase' => 'restoring', 'bytes' => 1000, 'totalBytes' => 1000, 'stage' => 2, 'stages' => 2]));

    expect([$dumped, $restoreStarts, $restored])->toBe([400, 500, 1000]);
});

it('reads a single-stage line as before and ignores stages it can’t place', function (array $line, int $bytes): void {
    expect(ImportCopyProgress::parse(progressLines(['phase' => 'restoring', ...$line])))->toBe($bytes);
})->with([
    'no stages' => [['bytes' => 300, 'totalBytes' => 1000], 300],
    'no total' => [['bytes' => 300, 'stage' => 2, 'stages' => 2], 300],
    'stage out of range' => [['bytes' => 300, 'totalBytes' => 1000, 'stage' => 3, 'stages' => 2], 300],
    'bytes past the total' => [['bytes' => 1500, 'totalBytes' => 1000, 'stage' => 1, 'stages' => 2], 500],
]);
