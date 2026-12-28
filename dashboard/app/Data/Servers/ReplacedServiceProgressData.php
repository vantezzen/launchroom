<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\ReplacedServiceKind;
use App\Enums\ReplacedServiceStatus;
use App\Models\Backups\RestoreRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * One service's row in the "Replace server" progress (docs/14 §5.3).
 */
final class ReplacedServiceProgressData extends Data
{
    /**
     * @param  array{snapshot: string, takenAt: string|null, pointInTime?: bool, restoredTo?: string|null}|null  $restore
     */
    public function __construct(
        public string $instance,
        public string $name,
        public ReplacedServiceKind $kind,
        public ?array $restore,
        public ReplacedServiceStatus $status,
        public ?string $message,
        /** When the backup was taken that can be restored instead of waiting; null: nothing to decide. */
        public ?CarbonInterface $backupFrom = null,
    ) {}

    public static function fromService(ReplacedServiceData $service, ?RestoreRun $replay = null): self
    {
        $backup = $replay instanceof RestoreRun && $service->canUseBackup($replay) ? $service->fallback['takenAt'] ?? null : null;

        return new self($service->instance, $service->name, $service->kind, $service->restore, $service->status, $service->message, $backup === null ? null : CarbonImmutable::parse($backup));
    }
}
