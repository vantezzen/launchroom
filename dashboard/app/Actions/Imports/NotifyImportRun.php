<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Jobs\Alerts\DeliverAlertJob;
use App\Models\Alerts\AlertChannel;
use App\Models\Alerts\AlertDelivery;
use App\Models\Imports\ImportRun;

/**
 * Tells the team that an import finished or waits for them (docs/25 §6.4):
 * a toast for whoever has the import pages open (`import.changed` with a
 * notice) and a delivery to every notification channel that subscribed to
 * import news (D124 channels, events `import_finished`, `import_needs_you`).
 */
final readonly class NotifyImportRun
{
    public function handle(ImportRun $run): void
    {
        [$event, $notice] = match ($run->status) {
            ImportRunStatus::NeedsYou => [AlertDeliveryEvent::ImportNeedsYou, 'needs_you'],
            ImportRunStatus::Finished, ImportRunStatus::FinishedWithIssues => [AlertDeliveryEvent::ImportFinished, 'finished'],
            default => [null, null],
        };

        if ($event === null) {
            return;
        }

        ImportChanged::about($run, $notice);

        $channels = AlertChannel::query()
            ->where('team_id', $run->team_id)
            ->where('enabled', true)
            ->orderBy('id')
            ->get()
            ->filter(static fn (AlertChannel $channel): bool => $channel->hears($event));

        foreach ($channels as $channel) {
            $delivery = new AlertDelivery(['import_run_id' => $run->id, 'channel_id' => $channel->id, 'event' => $event]);
            $delivery->save();
            dispatch(new DeliverAlertJob($delivery->id))->afterCommit();
        }
    }
}
