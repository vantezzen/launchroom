<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\Inputs\ReconnectImportSourceData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Imports\ImportVault;
use App\Services\Imports\SourceVerifier;
use Illuminate\Support\Facades\DB;

/**
 * A new token for a source ("Reconnect Railway", docs/25 §6.2): checked
 * with one read, sealed in place of the old one, and every run that
 * stopped reading this source continues from its checkpoint.
 */
final readonly class ReconnectImportSource
{
    public function __construct(
        private SourceVerifier $verifier,
        private ImportVault $vault,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ImportSource $source, ReconnectImportSourceData $data, AuditActor $actor): void
    {
        $token = $this->verifier->credential($source->kind, $data->token, $source->base_url, $source->allow_private_network, $data->code);
        $account = $this->verifier->verify($source->kind, $token, $source->base_url, $source->allow_private_network);

        DB::transaction(function () use ($source, $actor, $account, $token): void {
            $locked = ImportSource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $this->vault->storeToken($locked, $token);
            $locked->forceFill(['verified_at' => now(), 'last_error' => null, 'account' => mb_strcut($account->name, 0, 255)])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportSourceConnected,
                actor: $actor,
                teamId: $locked->team_id,
                subjectType: 'import_source',
                subjectId: $locked->public_id,
                meta: ['kind' => $locked->kind->value, 'reconnected' => true],
            ));

            $stopped = ImportRun::query()
                ->where('import_source_id', $locked->id)
                ->where('status', ImportRunStatus::Discovering->value)
                ->lockForUpdate()
                ->get();

            foreach ($stopped as $run) {
                $run->forceFill(['error' => null, 'discovery' => [...$run->discovery, 'failure' => null, 'missing' => []]])->save();
                ImportChanged::about($run);
                dispatch(new DiscoverImportSourceJob($run->id));
            }
        });
    }
}
