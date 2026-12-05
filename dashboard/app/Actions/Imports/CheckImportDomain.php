<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Domains\VerifyDomain;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStep;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Domain;
use App\Models\Imports\ImportRunItem;
use App\Support\Imports\ItemFlow;

/**
 * Check now, on the cutover page (docs/25 §6.5): the domain's live DNS
 * check runs at once (VerifyDomain, as the domains page does), and the
 * item moves to `live` when it passes.
 */
final readonly class CheckImportDomain
{
    public function __construct(
        private VerifyDomain $verify,
    ) {}

    public function handle(ImportRunItem $item): ImportRunItem
    {
        $domain = $item->kind === ImportItemKind::Domain && $item->domain_id !== null ? Domain::query()->find($item->domain_id) : null;

        if (! $domain instanceof Domain) {
            throw DomainRuleViolation::conflict('This domain isn’t added yet.');
        }

        $check = $this->verify->handle($domain);

        if ($check?->status === DnsCheckStatus::Ok && ItemFlow::through($item, ImportItemStep::Live)) {
            $item->message = 'launchroom serves it.';
            $item->save();
            ImportChanged::about($item->run);
        }

        return $item;
    }
}
