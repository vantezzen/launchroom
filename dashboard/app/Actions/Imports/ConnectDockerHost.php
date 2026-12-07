<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\Inputs\ConnectDockerHostData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\DockerHost\DockerHostReader;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * Starts reading one of the team's servers as a plain Docker host (D143,
 * docs/25 §2.6): only while the server's own switch allows it (its
 * launchroomd announces `hostInspection` with the expiry). The source
 * stores the server's public id in its sealed token slot, nothing else;
 * the run discovers it through a `host_inspection` task.
 */
final readonly class ConnectDockerHost
{
    public function __construct(
        private ImportVault $vault,
        private ImportRuns $runs,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(Team $team, ConnectDockerHostData $data, User $user, AuditActor $actor): ImportRun
    {
        $server = $team->servers()->where('public_id', $data->server)->whereNull('revoked_at')->first();

        if (! $server instanceof Server) {
            throw DomainRuleViolation::on('server', 'Pick one of the team’s servers.');
        }

        try {
            DockerHostReader::assertAllowed($server);
        } catch (SourceReaderFailed $e) {
            throw DomainRuleViolation::on('server', $e->getMessage());
        }

        return DB::transaction(function () use ($team, $server, $user, $actor): ImportRun {
            $source = new ImportSource([
                'team_id' => $team->id,
                'kind' => ImportSourceKind::DockerHost,
                'label' => mb_strcut("Docker on {$server->name}", 0, 100),
                'base_url' => null,
                'account' => mb_strcut($server->name, 0, 255),
                'scope' => null,
                'allow_private_network' => false,
                'keep' => false,
                'created_by' => $user->id,
            ]);
            $source->public_id = PublicId::generate(ImportSource::publicIdPrefix());
            $this->vault->storeToken($source, $server->public_id);
            $source->forceFill(['verified_at' => now()]);
            $source->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportSourceConnected,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'import_source',
                subjectId: $source->public_id,
                meta: ['kind' => ImportSourceKind::DockerHost->value, 'server' => $server->public_id],
            ));

            $run = $this->runs->open($source, $user);
            dispatch(new DiscoverImportSourceJob($run->id))->afterCommit();

            return $run;
        });
    }
}
