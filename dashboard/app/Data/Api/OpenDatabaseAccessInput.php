<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Data\RemoteAccess\OpenRemoteAccessData;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Data;

/**
 * Open a database for the caller's own address (docs/09 R39).
 */
final class OpenDatabaseAccessInput extends Data
{
    public function __construct(
        /** Rows only: never the schema, roles or settings. */
        public bool $allowWrites = false,
        public int $durationMinutes = 120,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['durationMinutes' => ['integer', Rule::in(OpenRemoteAccessData::DURATIONS)]];
    }
}
