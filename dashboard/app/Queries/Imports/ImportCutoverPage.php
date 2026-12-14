<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Canvas\DnsRecordData;
use App\Data\Domains\DnsCheckData;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\Pages\ImportCopyLatestData;
use App\Data\Imports\Pages\ImportCutoverDomainData;
use App\Data\Imports\Pages\ImportCutoverPageData;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\Imports\CutoverState;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Models\Domain;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\User;
use App\Queries\Dns\DnsSetupOffers;
use App\Services\Dns\EdgeAddresses;
use App\Support\Imports\CopyEstimate;
use App\Support\Imports\SourceGuide;
use App\Support\Links;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Props of `imports/cutover` (docs/25 §6.5): per imported domain who
 * serves it now (from its latest DNS check, the domains page's own), the
 * launchroom address to open first, the records to set; and the databases
 * whose copy can run again before the switch. launchroom never changes
 * DNS records by itself: Set up DNS (D156) writes them after a confirm.
 */
final readonly class ImportCutoverPage
{
    public function __construct(
        private ImportRunHeader $header,
        private EdgeAddresses $edges,
    ) {}

    public function for(ImportRun $run, User $user): ImportCutoverPageData
    {
        $plan = $run->plan ?? new ImportPlan;
        $items = ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->get();
        $domains = Domain::query()->whereKey($items->pluck('domain_id')->filter()->values()->all())->with('serviceInstance.service', 'serviceInstance.environment.project')->get()->keyBy('id');
        $records = $this->edges->records($run->team_id);
        $canUpdate = Gate::forUser($user)->allows('update', $run);
        $dnsSetup = DnsSetupOffers::for($run->team_id, $user);
        $rows = [];

        foreach ($items->where('kind', ImportItemKind::Domain) as $item) {
            $planned = array_find($plan->domains, static fn (PlannedDomainItem $domain): bool => $domain->key === $item->key);

            if (! $planned instanceof PlannedDomainItem || $item->status === ImportItemStatus::Skipped || $item->status === ImportItemStatus::Cancelled) {
                continue;
            }

            $domain = $item->domain_id === null ? null : $domains->get($item->domain_id);
            $check = $domain?->verification;
            $instance = $domain?->serviceInstance;
            $generated = $instance === null ? null : Domain::query()->where('service_instance_id', $instance->id)->where('kind', DomainKind::Generated->value)->value('hostname');

            $rows[] = new ImportCutoverDomainData(
                itemId: $item->public_id,
                hostname: $planned->hostname,
                project: $plan->project($planned->project)->name ?? $planned->project,
                service: $instance->service->name ?? $planned->service,
                serviceHref: $instance === null ? null : Links::service($instance),
                launchroomUrl: is_string($generated) ? 'https://'.$generated : null,
                state: $this->state($check),
                dnsAtSource: $planned->dnsAtSource,
                records: array_map(static fn (array $record): DnsRecordData => new DnsRecordData($record[0], $planned->hostname, $record[1]), $records),
                check: $check,
                sourceRecords: $planned->dnsAtSource ? $this->addressRecords($planned->sourceRecords) : [],
                domainId: $domain?->public_id,
                dnsSetup: $domain instanceof Domain ? $dnsSetup->offer($domain) : null,
            );
        }

        return new ImportCutoverPageData(
            run: $this->header->for($run, $user),
            domains: $rows,
            databases: $this->databases($run, $plan, $items, $canUpdate),
            lowerTtlHint: array_any($rows, static fn (ImportCutoverDomainData $row): bool => $row->state === CutoverState::AtSource),
            hints: SourceGuide::cutoverHints(ImportSourceKind::from($run->source_kind), $plan),
        );
    }

    private function state(?DnsCheckData $check): CutoverState
    {
        return match ($check?->status) {
            DnsCheckStatus::Ok => CutoverState::Live,
            DnsCheckStatus::Proxied => CutoverState::Switching,
            default => CutoverState::AtSource,
        };
    }

    /**
     * The source's records that send the name's traffic somewhere (the ones
     * launchroom's records replace); mail and text records stay as they are.
     *
     * @param  list<string>  $records  "TYPE name value"
     * @return list<string>
     */
    private function addressRecords(array $records): array
    {
        return array_values(array_filter($records, static fn (string $record): bool => in_array(strtoupper(strtok($record, ' ') ?: ''), ['A', 'AAAA', 'ALIAS', 'ANAME', 'CNAME'], true)));
    }

    /**
     * @param  Collection<int, ImportRunItem>  $items
     * @return list<ImportCopyLatestData>
     */
    private function databases(ImportRun $run, ImportPlan $plan, Collection $items, bool $canUpdate): array
    {
        $rows = [];

        foreach ($items->where('kind', ImportItemKind::Database) as $item) {
            $planned = $plan->dataItem($item->key);
            $choice = $planned?->question === null ? null : $plan->question($planned->question)?->choice();

            if (! $planned instanceof PlannedDataItem || ! in_array($planned->path, [DataPath::SameHost, DataPath::Url, DataPath::BackupFile], true) || in_array($choice, [NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty], true)) {
                continue;
            }

            $blocked = match (true) {
                ! $canUpdate => 'Only owners and admins copy data again.',
                $run->purged_at !== null => 'What launchroom read from the old platform was deleted 7 days after the import.',
                $item->status !== ImportItemStatus::Done => 'The first copy hasn’t finished.',
                default => null,
            };

            $rows[] = new ImportCopyLatestData(
                itemId: $item->public_id,
                // "postgres in staging": a lasting environment's copy next to production's.
                label: ($planned->targetDatabase ?? $planned->service).($planned->environment !== null ? ' in '.($plan->environment($planned->environment)->name ?? 'another environment') : ''),
                running: $item->state->copyAgain,
                copiedAt: $item->state->copiedAt,
                canRun: $blocked === null && ! $item->state->copyAgain,
                blocked: $blocked,
                estimate: CopyEstimate::sentence($item->state),
                consequence: CopyEstimate::consequence($run->source_label),
            );
        }

        return $rows;
    }
}
