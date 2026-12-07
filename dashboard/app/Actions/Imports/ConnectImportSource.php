<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\Inputs\ConnectImportSourceData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Services\Imports\SourceVerifier;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Connects a platform and starts reading it (docs/25 §2, §8.1 Connect):
 * the token is checked with one read first (missing scopes fail in place,
 * by name), then sealed into a new source (R50) and a run starts
 * discovering on the long lane. Only an instance owner may let a panel on
 * a private address be reached (R5).
 */
final readonly class ConnectImportSource
{
    public function __construct(
        private SourceReaderRegistry $readers,
        private SourceVerifier $verifier,
        private ImportVault $vault,
        private ImportRuns $runs,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws ValidationException|DomainRuleViolation
     */
    public function handle(Team $team, ConnectImportSourceData $data, User $user, AuditActor $actor): ImportRun
    {
        if (! $this->readers->supports($data->kind)) {
            throw DomainRuleViolation::on('kind', "Imports from {$data->kind->label()} aren’t available in this release.");
        }

        if (! $data->kind->connectsWithToken()) {
            throw DomainRuleViolation::on('kind', 'A Docker host is one of the team’s servers: pick it under A Docker host.');
        }

        if ($data->allowPrivateNetwork && ! $user->is_instance_owner) {
            throw DomainRuleViolation::on('allowPrivateNetwork', 'Only an instance owner can allow a panel on a private network (docs/09 R5).');
        }

        $baseUrl = $data->kind->selfHosted() ? $this->baseUrl($data->baseUrl, $data->kind, $data->allowPrivateNetwork) : null;
        $scope = $data->kind->selfHosted() || $data->scope === null || trim($data->scope) === '' ? null : trim($data->scope);
        // A platform with only a dashboard login (CapRover) signs in once; its session is what's stored, never the password.
        $token = $this->verifier->credential($data->kind, $data->token, $baseUrl, $data->allowPrivateNetwork, $data->code);
        $account = $this->verifier->verify($data->kind, $token, $baseUrl, $data->allowPrivateNetwork, $scope);
        $kept = $account->scope ?? $scope;

        return DB::transaction(function () use ($team, $data, $user, $actor, $baseUrl, $account, $kept, $token): ImportRun {
            $source = new ImportSource([
                'team_id' => $team->id,
                'kind' => $data->kind,
                // "Heroku (Heroku)" says nothing twice: an account named like its platform is the platform's label.
                'label' => mb_strcut($account->name !== '' && mb_strtolower($account->name) !== mb_strtolower($data->kind->label()) ? "{$data->kind->label()} ({$account->name})" : $data->kind->label(), 0, 100),
                'base_url' => $baseUrl,
                'account' => mb_strcut($account->name, 0, 255),
                'scope' => $kept === null ? null : mb_strcut($kept, 0, 255),
                'allow_private_network' => $data->allowPrivateNetwork,
                'keep' => $data->keep,
                'created_by' => $user->id,
            ]);
            $source->public_id = PublicId::generate(ImportSource::publicIdPrefix());
            $this->vault->storeToken($source, $token);
            $source->forceFill(['verified_at' => now()]);
            $source->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportSourceConnected,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'import_source',
                subjectId: $source->public_id,
                meta: array_filter(['kind' => $data->kind->value, 'address' => $baseUrl, 'privateNetwork' => $data->allowPrivateNetwork ?: null], static fn (mixed $value): bool => $value !== null),
            ));

            $run = $this->runs->open($source, $user);
            dispatch(new DiscoverImportSourceJob($run->id));

            return $run;
        });
    }

    /**
     * The panel's address: https (http only with the private-network
     * override), a host, an optional port and path, nothing else.
     *
     * @throws DomainRuleViolation
     */
    private function baseUrl(?string $input, ImportSourceKind $kind, bool $allowPrivateNetwork): string
    {
        $url = rtrim(trim((string) $input), '/');
        $parts = $url === '' || strlen($url) > 2048 ? false : parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

        if (! is_array($parts) || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$/', $host) !== 1) {
            throw DomainRuleViolation::on('baseUrl', "Enter the address of your {$kind->label()} panel, like https://".strtolower($kind->label()).'.example.com.');
        }

        if ($scheme !== 'https' && ($scheme !== 'http' || ! $allowPrivateNetwork)) {
            throw DomainRuleViolation::on('baseUrl', 'The address must use https. Only an instance owner can allow plain http for a panel on a private network.');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}".rtrim($parts['path'] ?? '', '/');
    }
}
