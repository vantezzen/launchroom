<?php

declare(strict_types=1);

namespace App\Support\Dns;

use App\Data\Dns\DnsHostPlanData;
use App\Data\Dns\DnsProviderRecordData;
use App\Data\Dns\DnsRecordChangeData;
use App\Enums\Dns\DnsRecordChange;

/**
 * The Set up DNS diff of one hostname (D156, docs/05 §5.1): from the
 * records the provider holds for the name to the ones that send visitors
 * to the team's servers. Pure: no provider calls.
 *
 * Rules, each covered by tests:
 * - only A, AAAA and CNAME records of the name itself change; every other
 *   type is listed as untouched and never removed;
 * - a CNAME is used only where nothing else lives at the name (a CNAME
 *   can't share it with MX or TXT records); otherwise A/AAAA to the edges;
 * - records already right are kept (only the proxy may change);
 * - a record of the same type gets the new value, the rest of the name's
 *   A/AAAA/CNAME records are removed (they would send some visitors
 *   elsewhere);
 * - refused, with the reason, when mail or another service (MX, SRV)
 *   points at the name and its address would change, or when the provider
 *   marks a record it would change read-only.
 */
final class DnsRecordDiff
{
    /** The record types launchroom writes. */
    public const array TYPES = ['A', 'AAAA', 'CNAME'];

    /**
     * @param  list<array{string, string}>  $addresses  [type, address] of the edges
     * @param  list<DnsProviderRecordData>  $existing  every record of the name
     * @param  list<string>  $usedBy  MX/SRV records of the zone that point at the name ("MX example.com")
     */
    public static function plan(
        string $hostname,
        string $domainId,
        ?string $zone,
        ?string $cnameTarget,
        array $addresses,
        array $existing,
        array $usedBy,
        bool $proxied,
        bool $proxyMatters,
    ): DnsHostPlanData {
        $managed = array_values(array_filter($existing, static fn (DnsProviderRecordData $record): bool => in_array($record->type, self::TYPES, true)));
        $others = array_values(array_filter($existing, static fn (DnsProviderRecordData $record): bool => ! in_array($record->type, self::TYPES, true)));
        $untouched = array_map(static fn (DnsProviderRecordData $record): string => $record->type.' '.$record->content, $others);
        $plan = new DnsHostPlanData($hostname, $domainId, $zone, untouched: $untouched);

        if ($cnameTarget !== null && $others === []) {
            $desired = [['CNAME', $cnameTarget]];
        } else {
            $desired = $addresses;

            if ($cnameTarget !== null) {
                $types = implode(', ', array_values(array_unique(array_map(static fn (DnsProviderRecordData $record): string => $record->type, $others))));
                $plan->note = "{$hostname} has {$types} records, which can’t sit next to a CNAME, so launchroom points it at your servers’ addresses.";
            }
        }

        if ($desired === []) {
            $plan->refusal = 'None of your servers that serve traffic has a public address yet.';

            return $plan;
        }

        $plan->changes = self::changes($hostname, $desired, $managed, $proxied, $proxyMatters);
        $changing = array_values(array_filter($plan->changes, static fn (DnsRecordChangeData $change): bool => in_array($change->change, [DnsRecordChange::Replace, DnsRecordChange::Remove, DnsRecordChange::Proxy], true)));
        $locked = array_values(array_filter($managed, static fn (DnsProviderRecordData $record): bool => $record->locked && array_any($changing, static fn (DnsRecordChangeData $change): bool => $change->recordId === $record->id)));
        $readdressed = array_values(array_filter($changing, static fn (DnsRecordChangeData $change): bool => $change->change !== DnsRecordChange::Proxy));

        if ($locked !== []) {
            $plan->refusal = "The provider marks the {$locked[0]->type} record of {$hostname} read-only (another product of theirs manages it). Change it there, then set up DNS again.";
        } elseif ($usedBy !== [] && $readdressed !== []) {
            $plan->refusal = "{$usedBy[0]} points at {$hostname}, so mail or another service uses its address. Changing its {$readdressed[0]->type} record would send that traffic to your servers. Point that record at its own name first (mail.example.com, for example), then set up DNS again.";
        }

        return $plan;
    }

    /**
     * @param  list<array{string, string}>  $desired
     * @param  list<DnsProviderRecordData>  $managed
     * @return list<DnsRecordChangeData>
     */
    private static function changes(string $hostname, array $desired, array $managed, bool $proxied, bool $proxyMatters): array
    {
        $changes = [];
        $left = $managed;
        $missing = [];

        foreach ($desired as [$type, $value]) {
            $index = array_find_key($left, static fn (DnsProviderRecordData $record): bool => $record->type === $type && self::same($type, $record->content, $value));

            if ($index === null) {
                $missing[] = [$type, $value];

                continue;
            }

            $record = $left[$index];
            unset($left[$index]);
            $changes[] = new DnsRecordChangeData(
                change: $proxyMatters && $record->proxied !== $proxied ? DnsRecordChange::Proxy : DnsRecordChange::Keep,
                type: $type,
                name: $hostname,
                from: $record->content,
                to: $value,
                proxied: $proxyMatters && $proxied,
                recordId: $record->id,
            );
        }

        foreach ($missing as [$type, $value]) {
            $index = array_find_key($left, static fn (DnsProviderRecordData $record): bool => $record->type === $type);
            $record = $index === null ? null : $left[$index];

            if ($index !== null) {
                unset($left[$index]);
            }

            $changes[] = new DnsRecordChangeData(
                change: $record === null ? DnsRecordChange::Add : DnsRecordChange::Replace,
                type: $type,
                name: $hostname,
                from: $record?->content,
                to: $value,
                proxied: $proxyMatters && $proxied,
                recordId: $record?->id,
            );
        }

        foreach ($left as $record) {
            $changes[] = new DnsRecordChangeData(DnsRecordChange::Remove, $record->type, $hostname, $record->content, null, $record->proxied, $record->id);
        }

        // Removals first, as the provider applies them (a CNAME replacing A records).
        usort($changes, static fn (DnsRecordChangeData $a, DnsRecordChangeData $b): int => self::order($a->change) <=> self::order($b->change));

        return $changes;
    }

    private static function order(DnsRecordChange $change): int
    {
        return match ($change) {
            DnsRecordChange::Remove => 0,
            DnsRecordChange::Replace => 1,
            DnsRecordChange::Proxy => 2,
            DnsRecordChange::Add => 3,
            DnsRecordChange::Keep => 4,
        };
    }

    private static function same(string $type, string $a, string $b): bool
    {
        if ($type === 'CNAME') {
            return strtolower(rtrim($a, '.')) === strtolower(rtrim($b, '.'));
        }

        $packedA = @inet_pton($a);
        $packedB = @inet_pton($b);

        return $packedA !== false && $packedA === $packedB;
    }
}
