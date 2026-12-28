<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\Backups\BackupSubject;
use App\Enums\ServerReplacementStatus;
use App\Models\Backups\RestoreRun;
use App\Models\ServerReplacement;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * Progress of a "Replace server" run (docs/14 §5.3).
 */
final class ServerReplacementData extends Data
{
    /**
     * @param  list<ReplacedServiceProgressData>  $services
     */
    public function __construct(
        public string $id,
        public ServerReplacementStatus $status,
        public string $oldServer,
        public string $oldServerId,
        public string $newServer,
        public string $newServerId,
        public array $services,
        public bool $recovery,
        public ?string $error,
        public ?CarbonInterface $createdAt,
        public ?CarbonInterface $finishedAt,
    ) {}

    public static function fromReplacement(ServerReplacement $replacement): self
    {
        $services = array_values($replacement->services->items());
        $replays = RestoreRun::query()->where('server_replacement_id', $replacement->id)->where('subject', BackupSubject::BaseBackup->value)->get()->keyBy('public_id');

        return new self(
            $replacement->public_id,
            $replacement->status,
            $replacement->oldServer->name,
            $replacement->oldServer->public_id,
            $replacement->newServer->name,
            $replacement->newServer->public_id,
            array_map(static fn (ReplacedServiceData $service): ReplacedServiceProgressData => ReplacedServiceProgressData::fromService($service, $replays->get($service->restoreRuns[0] ?? '')), $services),
            $replacement->recovery,
            $replacement->error,
            $replacement->created_at,
            $replacement->finished_at,
        );
    }
}
