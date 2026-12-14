<?php

declare(strict_types=1);

namespace App\Actions\Domains;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Dns\DnsHostPlanData;
use App\Data\Dns\DnsRecordChangeData;
use App\Data\Dns\DnsSetupPlanData;
use App\Enums\AuditAction;
use App\Enums\Dns\DnsRecordChange;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DnsProviderFailed;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Domains\VerifyDomainJob;
use App\Models\Dns\DnsConnection;
use App\Models\Domain;
use App\Services\Crypto\SealedColumns;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use App\Services\Dns\DnsSetupPlanner;
use App\Support\Dns\DnsRecordDiff;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Set up DNS, after the confirm (D156, docs/05 §5.1): reads the provider
 * again and recomputes the diff; when it isn't the one the user confirmed
 * (the fingerprint differs), nothing is written. Otherwise each zone's
 * changes go in one Cloudflare batch (all or nothing per zone), records it
 * writes carry the comment `launchroom: <domain id>`, names launchroom
 * refused stay as they are, and the DNS check of every domain runs again.
 * Only A, AAAA and CNAME records of the domains' own names are written or
 * removed, checked here once more before anything is sent. The caller
 * authorized the connection and every domain.
 */
final readonly class ApplyDnsRecords
{
    public function __construct(
        private DnsSetupPlanner $planner,
        private CloudflareDnsApi $cloudflare,
        private SealedColumns $sealed,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  Collection<int, Domain>  $domains
     *
     * @throws DomainRuleViolation
     */
    public function handle(DnsConnection $connection, Collection $domains, bool $proxied, string $fingerprint, AuditActor $actor): DnsSetupPlanData
    {
        $plan = $this->planner->plan($connection, $domains, $proxied);

        if (! hash_equals($plan->fingerprint, $fingerprint)) {
            throw DomainRuleViolation::conflict('The records at Cloudflare changed since you looked. Review the changes again.');
        }

        $batches = $this->batches($plan);

        if ($batches === []) {
            return $plan;
        }

        try {
            $token = $this->sealed->reveal($connection, 'token') ?? throw DecryptionFailed::malformed();
        } catch (DecryptionFailed) {
            throw DomainRuleViolation::on('general', 'The Cloudflare token can’t be read. Connect Cloudflare again in Settings → DNS.');
        }

        $done = [];

        foreach ($batches as $zoneId => $batch) {
            try {
                $this->cloudflare->batch($token, $zoneId, $batch['deletes'], $batch['patches'], $batch['posts']);
                $done[] = $batch['zone'];
            } catch (DnsProviderFailed $failed) {
                $this->record($connection, $plan, $done, $actor);

                throw DomainRuleViolation::on('general', ($done === [] ? '' : 'Changed the records in '.implode(', ', $done).'. ').$failed->getMessage());
            }
        }

        $this->record($connection, $plan, $done, $actor);

        return $plan;
    }

    /**
     * The changes per zone in Cloudflare's batch shape, after checking that
     * every one is an A, AAAA or CNAME record of a planned name.
     *
     * @return array<string, array{zone: string, deletes: list<string>, patches: list<array{id: string, type: string, name: string, content: string, proxied: bool, comment: string}>, posts: list<array{type: string, name: string, content: string, proxied: bool, comment: string}>}>
     */
    private function batches(DnsSetupPlanData $plan): array
    {
        $batches = [];

        foreach ($plan->hosts as $host) {
            if ($host->refusal !== null || $host->zoneId === null || $host->zone === null || $host->changeCount() === 0) {
                continue;
            }

            $batch = $batches[$host->zoneId] ?? ['zone' => $host->zone, 'deletes' => [], 'patches' => [], 'posts' => []];
            $comment = 'launchroom: '.$host->domainId;

            foreach ($host->changes as $change) {
                $this->guard($host, $change);
                $record = ['type' => $change->type, 'name' => $host->hostname, 'content' => (string) $change->to, 'proxied' => $change->proxied, 'comment' => $comment];

                if ($change->change === DnsRecordChange::Remove) {
                    $batch['deletes'][] = (string) $change->recordId;
                } elseif ($change->change === DnsRecordChange::Replace || $change->change === DnsRecordChange::Proxy) {
                    $batch['patches'][] = ['id' => (string) $change->recordId, ...$record];
                } elseif ($change->change === DnsRecordChange::Add) {
                    $batch['posts'][] = $record;
                }
            }

            $batches[$host->zoneId] = $batch;
        }

        return $batches;
    }

    /**
     * Defence in depth: the diff never produces anything else, and nothing
     * else is ever sent.
     */
    private function guard(DnsHostPlanData $host, DnsRecordChangeData $change): void
    {
        $needsId = in_array($change->change, [DnsRecordChange::Remove, DnsRecordChange::Replace, DnsRecordChange::Proxy], true);

        if (! in_array($change->type, DnsRecordDiff::TYPES, true) || $change->name !== $host->hostname
            || ($needsId && $change->recordId === null)
            || ($change->change !== DnsRecordChange::Remove && $change->to === null)) {
            throw new LogicException('Set up DNS refused a change outside the domain’s own A, AAAA and CNAME records.');
        }
    }

    /**
     * @param  list<string>  $zones  the zones whose batch went through
     */
    private function record(DnsConnection $connection, DnsSetupPlanData $plan, array $zones, AuditActor $actor): void
    {
        $applied = array_values(array_filter($plan->hosts, static fn (DnsHostPlanData $host): bool => $host->zone !== null && in_array($host->zone, $zones, true) && $host->refusal === null));

        if ($applied === []) {
            return;
        }

        $records = [];

        foreach ($applied as $host) {
            foreach ($host->changes as $change) {
                if ($change->change->changes()) {
                    $records[] = "{$change->change->value} {$change->type} {$host->hostname}";
                }
            }
        }

        DB::transaction(function () use ($connection, $plan, $applied, $records, $actor): void {
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DomainDnsRecordsApplied,
                actor: $actor,
                teamId: $connection->team_id,
                subjectType: 'dns_connection',
                subjectId: $connection->public_id,
                meta: [
                    'provider' => $plan->provider->value,
                    'proxied' => $plan->proxied,
                    'domains' => array_values(array_unique(array_map(static fn (DnsHostPlanData $host): string => $host->domainId, $applied))),
                    'records' => array_slice($records, 0, 100),
                ],
            ));

            $domains = Domain::query()
                ->where('team_id', $connection->team_id)
                ->whereIn('public_id', array_map(static fn (DnsHostPlanData $host): string => $host->domainId, $applied))
                ->get(['id']);

            foreach ($domains as $domain) {
                dispatch(new VerifyDomainJob($domain->id))->afterCommit()->delay(now()->addSeconds(10));
            }
        });
    }
}
