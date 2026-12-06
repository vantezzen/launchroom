<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Domains\AddDomain;
use App\Actions\Domains\RemoveDomain;
use App\Actions\Domains\UpdateDomainRouting;
use App\Data\Audit\AuditActor;
use App\Data\Blueprints\BlueprintDomain;
use App\Data\Domains\DomainRoutingData;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDomainItem;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Domain;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Hostname;
use App\Support\Imports\ItemFlow;
use Illuminate\Support\Facades\DB;

/**
 * One domain of an import (docs/25 §6.5): added to the imported service
 * (AddDomain, with its www redirect) as soon as the project exists, so
 * it serves the moment DNS points here, then done at the `dns` step;
 * `live` once its DNS check passes. A domain another launchroom service
 * took in the meantime becomes the domain_taken question: "Move it here"
 * removes it there first, "Leave it" skips the item.
 */
final readonly class AdvanceDomainItem
{
    public function __construct(
        private AddDomain $add,
        private UpdateDomainRouting $routing,
        private RemoveDomain $remove,
    ) {}

    public function handle(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        if ($item->domain_id !== null) {
            return $this->live($item);
        }

        if ($item->status->isSettled()) {
            return false;
        }

        $planned = $this->planned($run, $item);
        $project = $run->items->firstWhere('key', $item->project_key);

        if (! $planned instanceof PlannedDomainItem || ! $project instanceof ImportRunItem) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'This domain isn’t in the plan anymore.');
        }

        if (in_array($project->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped with its project.');
        }

        $serviceId = $project->state->services[$planned->service] ?? null;

        if ($serviceId === null || $project->state->environmentId === null) {
            return false;
        }

        $instance = ServiceInstance::query()->where('environment_id', $project->state->environmentId)->where('service_id', $serviceId)->first();

        if (! $instance instanceof ServiceInstance) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'The service was removed from the project.');
        }

        $existing = Domain::query()->where('hostname', $planned->hostname)->first();

        if ($existing instanceof Domain && $existing->service_instance_id === $instance->id) {
            return $this->added($item, $existing);
        }

        // The www name of a domain added with its redirect comes with it.
        if ($planned->redirectTo !== null && $this->companion($run, $planned) instanceof PlannedDomainItem) {
            return $existing instanceof Domain && $this->taken($run, $item, $planned, $existing, $instance, $user);
        }

        if ($existing instanceof Domain) {
            return $this->taken($run, $item, $planned, $existing, $instance, $user);
        }

        return $this->add($run, $item, $planned, $instance, $user);
    }

    private function add(ImportRun $run, ImportRunItem $item, PlannedDomainItem $planned, ServiceInstance $instance, User $user): bool
    {
        try {
            $domain = DB::transaction(function () use ($run, $planned, $instance, $user): Domain {
                $domain = $this->add->handle($instance, $planned->hostname, AuditActor::user($user), $planned->redirectTo, $this->www($run, $planned));

                // The response headers it had at the source (D127).
                return $planned->headers === [] ? $domain : $this->routing->handle($domain, DomainRoutingData::forHeaders($planned->headers), AuditActor::user($user));
            });
        } catch (DomainRuleViolation $e) {
            return ItemFlow::to($item, ImportItemStatus::Failed, $e->getMessage());
        }

        return $this->added($item, $domain);
    }

    private function taken(ImportRun $run, ImportRunItem $item, PlannedDomainItem $planned, Domain $existing, ServiceInstance $instance, User $user): bool
    {
        $id = NeedsYouType::DomainTaken->value.':'.$planned->hostname;
        $question = $run->plan?->question($id);

        if (! $question instanceof NeedsYouQuestion && $run->plan !== null) {
            $question = new NeedsYouQuestion(
                id: $id,
                type: NeedsYouType::DomainTaken,
                wait: NeedsYouType::DomainTaken->wait(),
                subject: $planned->hostname,
                title: "{$planned->hostname} is in use",
                choices: NeedsYouType::DomainTaken->choices(),
                project: $planned->project,
                detail: 'Another launchroom service took this domain while the import ran. Leave it there, or move it to the imported service.',
                suggestion: $planned->hostname,
            );
            $plan = clone $run->plan;
            $plan->questions = [...$plan->questions, $question];
            $run->plan = $plan;
        }

        $answer = $question?->answer?->choice;

        if ($answer === NeedsYouChoice::Leave) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Stays on the service that has it.');
        }

        if ($answer !== NeedsYouChoice::MoveHere) {
            $item->state = $item->state->changed(['question' => $id]);
            $item->save();

            return ItemFlow::to($item, ImportItemStatus::Waiting, "{$planned->hostname} is in use by another service.");
        }

        DB::transaction(fn () => $this->remove->handle($existing, AuditActor::user($user)));

        return $this->add($run, $item, $planned, $instance, $user);
    }

    private function added(ImportRunItem $item, Domain $domain): bool
    {
        $item->domain_id = $domain->id;
        $serviceId = $domain->serviceInstance()->value('service_id');
        $item->service_id = is_int($serviceId) ? $serviceId : null;
        $item->state = $item->state->changed(['question' => null]);
        ItemFlow::to($item, ImportItemStatus::Done, 'Point its DNS here when you switch.');
        $item->save();
        $this->live($item);

        return true;
    }

    private function live(ImportRunItem $item): bool
    {
        if ($item->step === ImportItemStep::Live) {
            return false;
        }

        if (Domain::query()->find($item->domain_id)?->verification?->status !== DnsCheckStatus::Ok) {
            return false;
        }

        ItemFlow::through($item, ImportItemStep::Live);
        $item->message = 'launchroom serves it.';
        $item->save();

        return true;
    }

    private function planned(ImportRun $run, ImportRunItem $item): ?PlannedDomainItem
    {
        foreach ($run->plan->domains ?? [] as $domain) {
            if ($domain->key === $item->key) {
                return $domain;
            }
        }

        return null;
    }

    /** The planned domain of the same service this one redirects to, which adds it as its www redirect. */
    private function companion(ImportRun $run, PlannedDomainItem $planned): ?PlannedDomainItem
    {
        foreach ($run->plan->domains ?? [] as $domain) {
            if ($domain->service === $planned->service && $domain->project === $planned->project && $domain->hostname === $planned->redirectTo && 'www.'.$domain->hostname === $planned->hostname) {
                return $domain;
            }
        }

        return null;
    }

    /** Whether the planned blueprint adds this domain with its www redirect. */
    private function www(ImportRun $run, PlannedDomainItem $planned): bool
    {
        $service = null;

        foreach ($run->plan?->project($planned->project)->blueprint->services ?? [] as $candidate) {
            if ($candidate->key === $planned->service) {
                $service = $candidate;
            }
        }

        return array_any($service?->allDomains() ?? [], static fn (BlueprintDomain $domain): bool => Hostname::normalize($domain->hostname) === $planned->hostname && $domain->www);
    }
}
