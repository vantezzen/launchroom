<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Enums\Security\ImpactClass;

/**
 * A "thing to fix" on the Security page (docs/22 §5.6, D107): every open
 * finding of one package, however many advisories and services it has,
 * because one update fixes them together. Its key is stable across
 * evaluations and safe in alert subjects and URL fragments. The impact
 * line turns the advisories' weakness types (CWE, classified by Impact)
 * into what an attacker could do, in plain words. Pure.
 */
final class FixGroup
{
    /** `fix_` and 16 hex characters of the package's hash. */
    public const string KEY_PATTERN = '/^fix_[0-9a-f]{16}$/D';

    public static function key(string $ecosystem, string $name): string
    {
        return 'fix_'.substr(hash('sha256', $ecosystem."\0".$name), 0, 16);
    }

    /**
     * "Attackers could run code on the server, get past authorization and
     * more." (the two most serious kinds). Null when no CWE is known.
     *
     * @param  list<string>  $cweIds  of every advisory in the group
     */
    public static function impact(array $cweIds): ?string
    {
        $kinds = self::kinds($cweIds);
        $first = $kinds[0] ?? null;
        $second = $kinds[1] ?? null;

        if ($first === null) {
            return null;
        }

        return 'Attackers could '.match (true) {
            $second === null => $first,
            count($kinds) === 2 => "{$first} or {$second}",
            default => "{$first}, {$second} and more",
        }.'.';
    }

    /**
     * What an attacker could do ("run code on the server", the classes of
     * Impact), most serious first; empty when no CWE is mapped.
     *
     * @param  list<string>  $cweIds
     * @return list<string>
     */
    public static function kinds(array $cweIds): array
    {
        return array_values(array_filter(array_map(static fn (ImpactClass $class): ?string => $class->words(), Impact::classes($cweIds))));
    }

    /**
     * The highest of the given versions (comparable ecosystems), else the
     * first one; null for none.
     *
     * @param  list<string>  $versions
     */
    public static function highest(array $versions): ?string
    {
        $best = null;

        foreach ($versions as $version) {
            if ($best === null || (VersionOrder::compare($version, $best) ?? 0) > 0) {
                $best = $version;
            }
        }

        return $best;
    }
}
