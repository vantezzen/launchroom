<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Transfers\CreateUpload;
use App\Data\Imports\PlannedDataItem;
use App\Data\Transfers\Inputs\CreateTransferInput;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Transfers\TransferPurpose;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataTransfer;
use App\Models\User;
use App\Queries\Imports\ImportDataTarget;

/**
 * Announces a dump the user uploads for one database item of an import
 * (docs/25 §6.2): an ordinary D55 upload to the database service, linked
 * to the item, which then copies it into its own logical database (a
 * central server's `blog` stays `blog`, not the service's default one).
 */
final readonly class CreateImportUpload
{
    public function __construct(
        private CreateUpload $create,
    ) {}

    public function handle(ImportRunItem $item, CreateTransferInput $input, User $user): DataTransfer
    {
        $run = $item->run;
        $planned = $run->plan?->dataItem($item->key);
        $choice = $planned?->question === null ? null : $run->plan->question($planned->question)?->choice();

        if ($item->kind !== ImportItemKind::Database || ! $planned instanceof PlannedDataItem
            || ($planned->path !== DataPath::Upload && $choice !== NeedsYouChoice::Upload)) {
            throw DomainRuleViolation::on('item', 'This copy doesn’t take an upload.');
        }

        if ($item->status !== ImportItemStatus::Waiting || $item->state->transferId !== null) {
            throw DomainRuleViolation::conflict('This copy isn’t waiting for an upload now.');
        }

        $owner = ImportDataTarget::owner($run, $item);
        $instance = $owner instanceof ImportRunItem ? ImportDataTarget::instance($owner, $planned) : null;

        if (! $instance instanceof ServiceInstance) {
            throw DomainRuleViolation::on('item', 'The database service isn’t created yet.');
        }

        $transfer = $this->create->handle($instance, new CreateTransferInput(TransferPurpose::DatabaseImport->value, $input->fileName, $input->sizeBytes), $user);
        $transfer->forceFill(['import_run_item_id' => $item->id])->save();

        return $transfer;
    }
}
