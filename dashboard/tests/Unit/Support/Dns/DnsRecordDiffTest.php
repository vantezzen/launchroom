<?php

declare(strict_types=1);

use App\Data\Dns\DnsProviderRecordData;
use App\Data\Dns\DnsRecordChangeData;
use App\Enums\Dns\DnsRecordChange;
use App\Support\Dns\DnsRecordDiff;

/*
| Set up DNS (D156): the diff of one name. Only A, AAAA and CNAME records of
| the name change; mail and other services are never broken silently.
*/

function diffRecord(string $type, string $content, bool $proxied = false, bool $locked = false, ?string $id = null): DnsProviderRecordData
{
    return new DnsProviderRecordData($id ?? md5($type.$content), $type, 'shop.example.com', $content, $proxied, $locked);
}

/**
 * @return list<string> "change TYPE from → to"
 */
function diffLines(array $changes): array
{
    return array_map(static fn (DnsRecordChangeData $change): string => trim("{$change->change->value} {$change->type} ".($change->from ?? '').' → '.($change->to ?? '')), $changes);
}

const DNS_DIFF_EDGES = [['A', '198.51.100.4'], ['AAAA', '2001:db8::4']];

test('an empty name gets a CNAME to the generated name', function (): void {
    $plan = DnsRecordDiff::plan('shop.example.com', 'dom_1', 'example.com', 'web-production.shop.apps.example.com', DNS_DIFF_EDGES, [], [], false, true);

    expect($plan->refusal)->toBeNull()
        ->and(diffLines($plan->changes))->toBe(['add CNAME  → web-production.shop.apps.example.com'])
        ->and($plan->changeCount())->toBe(1);
});

test('A records at the name are replaced by the CNAME (removed first)', function (): void {
    $plan = DnsRecordDiff::plan('shop.example.com', 'dom_1', 'example.com', 'web.apps.example.com', DNS_DIFF_EDGES, [diffRecord('A', '203.0.113.9'), diffRecord('AAAA', '2001:db8::9')], [], false, true);

    expect(diffLines($plan->changes))->toBe([
        'remove A 203.0.113.9 →',
        'remove AAAA 2001:db8::9 →',
        'add CNAME  → web.apps.example.com',
    ]);
});

test('without a generated name the edges get A and AAAA, an old A is replaced', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, DNS_DIFF_EDGES, [diffRecord('A', '203.0.113.9')], [], false, true);

    expect(diffLines($plan->changes))->toBe([
        'replace A 203.0.113.9 → 198.51.100.4',
        'add AAAA  → 2001:db8::4',
    ]);
});

test('records already right are kept, written addresses compare canonically', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, DNS_DIFF_EDGES, [diffRecord('A', '198.51.100.4'), diffRecord('AAAA', '2001:0db8:0000::4')], [], false, true);

    expect(array_map(static fn (DnsRecordChangeData $change): DnsRecordChange => $change->change, $plan->changes))->toBe([DnsRecordChange::Keep, DnsRecordChange::Keep])
        ->and($plan->changeCount())->toBe(0);
});

test('only the proxy changes when the records are right', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, [['A', '198.51.100.4']], [diffRecord('A', '198.51.100.4', proxied: false)], [], true, true);

    expect($plan->changes[0]->change)->toBe(DnsRecordChange::Proxy)
        ->and($plan->changes[0]->proxied)->toBeTrue();
});

test('MX, TXT and other records are never changed and a CNAME isn’t put next to them', function (): void {
    $plan = DnsRecordDiff::plan('shop.example.com', 'dom_1', 'example.com', 'web.apps.example.com', DNS_DIFF_EDGES, [diffRecord('TXT', 'v=spf1 -all'), diffRecord('MX', 'mx.mail.test'), diffRecord('A', '203.0.113.9')], [], false, true);

    expect($plan->refusal)->toBeNull()
        ->and($plan->untouched)->toBe(['TXT v=spf1 -all', 'MX mx.mail.test'])
        ->and($plan->note)->toContain('TXT, MX')
        ->and(array_map(static fn (DnsRecordChangeData $change): string => $change->type, $plan->changes))->each->toBeIn(DnsRecordDiff::TYPES)
        ->and(diffLines($plan->changes))->toBe(['replace A 203.0.113.9 → 198.51.100.4', 'add AAAA  → 2001:db8::4']);
});

test('refused when mail points at the name and its address would change', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, DNS_DIFF_EDGES, [diffRecord('A', '203.0.113.9')], ['The MX record of example.com'], false, true);

    expect($plan->refusal)->toContain('The MX record of example.com points at example.com')
        ->and($plan->changeCount())->toBe(0);
});

test('mail pointing at the name doesn’t block adding records to an empty name', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, DNS_DIFF_EDGES, [], ['The MX record of example.com'], false, true);

    expect($plan->refusal)->toBeNull()->and($plan->changeCount())->toBe(2);
});

test('refused when a record that would change is read-only at the provider', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, DNS_DIFF_EDGES, [diffRecord('A', '203.0.113.9', locked: true)], [], false, true);

    expect($plan->refusal)->toContain('read-only');
});

test('refused when no edge has a public address', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, [], [], [], false, true);

    expect($plan->refusal)->toContain('public address')->and($plan->changes)->toBe([]);
});

test('extra A records that point elsewhere are removed, so every visitor reaches the servers', function (): void {
    $plan = DnsRecordDiff::plan('example.com', 'dom_1', 'example.com', null, [['A', '198.51.100.4']], [diffRecord('A', '198.51.100.4'), diffRecord('A', '203.0.113.9')], [], false, true);

    expect(diffLines($plan->changes))->toBe(['remove A 203.0.113.9 →', 'keep A 198.51.100.4 → 198.51.100.4']);
});
