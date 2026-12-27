<?php

declare(strict_types=1);

namespace App\Data\Backups;

use App\Enums\Backups\RestoreMode;
use App\Support\Protocol\Grammar;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** GET backups/services/{serviceInstance}/restore-plan (D170): the restore as the dialog has it now. */
final class RestorePlanQuery extends Data
{
    public function __construct(
        public RestoreMode $mode,
        public ?string $snapshot = null,
        public bool $pointInTime = false,
        public ?string $at = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'snapshot' => ['exclude_if:pointInTime,true', 'required', 'string', 'regex:'.Grammar::SNAPSHOT_ID],
            'at' => ['nullable', 'date'],
        ];
    }

    public function point(): ?CarbonImmutable
    {
        return $this->at === null ? null : CarbonImmutable::parse($this->at)->utc();
    }
}
