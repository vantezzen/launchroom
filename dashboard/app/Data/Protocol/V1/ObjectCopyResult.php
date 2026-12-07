<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * TaskCompletion.objectCopy (protocol ObjectCopyResult, D144): what an
 * object_copy task listed, copied, skipped or found.
 */
final class ObjectCopyResult extends Data
{
    /**
     * @param  'inspect'|'copy'|'scan'  $mode
     * @param  list<string>|null|Optional  $sampleKeys
     * @param  list<array{key: string, reason: string}>|null|Optional  $failures
     * @param  list<array{table: string, column: string, prefix: int, rows: int, capped?: bool}>|null|Optional  $columns
     */
    public function __construct(
        #[In(['inspect', 'copy', 'scan'])]
        public string $mode,
        #[Min(0)]
        public int $durationMs,
        #[Min(0)]
        public int|Optional $objects = new Optional,
        #[Min(0)]
        public int|Optional $bytes = new Optional,
        #[Min(0)]
        public int|Optional $largest = new Optional,
        public bool|Optional $overLimit = new Optional,
        public array|null|Optional $sampleKeys = new Optional,
        #[Min(0)]
        public int|Optional $present = new Optional,
        #[Min(0)]
        public int|Optional $copied = new Optional,
        #[Min(0)]
        public int|Optional $copiedBytes = new Optional,
        #[Min(0)]
        public int|Optional $failed = new Optional,
        public array|null|Optional $failures = new Optional,
        public array|null|Optional $columns = new Optional,
        #[Min(0)]
        public int|Optional $columnsScanned = new Optional,
        #[Min(0)]
        public int|Optional $columnsSkipped = new Optional,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'sampleKeys' => ['sometimes', 'nullable', 'array', 'max:5'],
            'sampleKeys.*' => ['string', 'max:256'],
            'failures' => ['sometimes', 'nullable', 'array', 'max:8'],
            'failures.*.key' => ['required', 'string', 'max:256'],
            'failures.*.reason' => ['required', 'string', 'max:256'],
            'columns' => ['sometimes', 'nullable', 'array', 'max:256'],
            'columns.*.table' => ['required', 'string', 'max:128'],
            'columns.*.column' => ['required', 'string', 'max:64'],
            'columns.*.prefix' => ['required', 'integer', 'min:0', 'max:15'],
            'columns.*.rows' => ['required', 'integer', 'min:0'],
            'columns.*.capped' => ['sometimes', 'boolean'],
        ];
    }
}
