<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Data\Security\FindingCheckData;
use App\Enums\Security\FindingLevel;
use App\Enums\Security\FindingReason;
use App\Enums\Security\ImpactClass;
use App\Enums\Security\Severity;

/**
 * The outcome rules of docs/22 §5.2 (D140): a finding is "Action needed" (stored
 * `action_needed`) when every rule A1–A6 and A8 holds and no automatic fix
 * handles it (A9); A7, dismissal, is the finding's status. An automatic fix
 * that covers it (expected or pending) makes it "Fixing automatically"
 * whatever the other rules say; a failed or stalled one leaves it to them.
 * Known exploited lifts A2c, A3, A4, A5, A6 and A8, never A1, dev or
 * browser scope, an OS package off the exposed list, or A9. Severity alone
 * never makes a finding urgent: A8 asks what an attacker could do. When in
 * doubt it goes to "Other findings". Pure: everything it needs is in FindingFacts.
 */
final class FindingRules
{
    public static function evaluate(FindingFacts $facts): FindingVerdict
    {
        $kev = $facts->knownExploited;
        $checks = [];
        $reasons = [];

        // A1: a live deployment outside previews.
        $checks[] = self::check('A1', ! $facts->preview, $facts->preview ? 'Preview environment' : 'In a live deployment outside previews');

        if ($facts->preview) {
            $reasons[] = FindingReason::Preview;
        }

        // A2: the component may run when the service handles requests.
        [$passed, $label, $reason] = self::runs($facts);
        $checks[] = self::check('A2', $passed, $label);

        if ($reason !== null) {
            $reasons[] = $reason;
        }

        // A3: high or critical (the GHSA label, else CVSS ≥ 7.0: resolved
        // into `severity` in that order, docs/22 §4.5), or known exploited.
        $severe = $facts->severity->isHighOrCritical();
        $checks[] = self::check('A3', $severe || $kev, self::severityLabel($facts, $severe));

        if (! $severe && ! $kev) {
            $reasons[] = $facts->severity === Severity::Unknown ? FindingReason::SeverityUnknown : FindingReason::LowSeverity;
        }

        // A4: a fixed version exists, or known exploited.
        $checks[] = self::check('A4', $facts->fixed || $kev, match (true) {
            $facts->fixed => $facts->fixedVersion !== null ? "Fixed in {$facts->fixedVersion}" : 'A fixed version exists',
            $kev => 'No fixed version yet, but it is known to be exploited',
            default => 'No fixed version yet',
        });

        if (! $facts->fixed && ! $kev) {
            $reasons[] = FindingReason::NoFix;
        }

        // A5: reachable over the network (N/A or no vector), or known exploited.
        $network = $facts->attackVector === null || in_array($facts->attackVector, ['N', 'A'], true);
        $checks[] = self::check('A5', $network || $kev, $network ? 'Can be triggered over the network' : 'Needs local access to the server');

        if (! $network && ! $kev) {
            $reasons[] = FindingReason::LocalVector;
        }

        // A6: the service is public, or known exploited.
        $checks[] = self::check('A6', $facts->public || $kev, $facts->public
            ? ($facts->domain !== null ? "Public on {$facts->domain}" : 'Has a public domain')
            : 'No public domain');

        if (! $facts->public && ! $kev) {
            $reasons[] = FindingReason::NotPublic;
        }

        // A8: what an attacker could do. Code execution, getting past
        // access checks, injection that reaches data and reading data are
        // urgent; denial of service and other limited kinds never are. An
        // advisory without a mapped CWE counts only when it is critical.
        $impact = $facts->impact;
        $serious = $impact->urgent() || ($impact === ImpactClass::Unknown && $facts->severity === Severity::Critical);
        $checks[] = self::check('A8', $serious || $kev, self::impactLabel($facts, $serious));

        if (! $serious && ! $kev && $impact->reason() instanceof FindingReason) {
            $reasons[] = $impact->reason();
        }

        $level = $reasons === [] ? FindingLevel::ActionNeeded : FindingLevel::WorthKnowing;

        // A9: no automatic fix handles it. One that does makes it "Fixing
        // automatically"; one that failed falls back to the rules above.
        if ($facts->autoFix instanceof AutoFixCoverage) {
            $checks[] = self::check('A9', ! $facts->autoFix->covers(), $facts->autoFix->label);

            if ($facts->autoFix->covers()) {
                $level = FindingLevel::Fixing;
            }
        }

        return new FindingVerdict($level, $reasons, $checks);
    }

    /**
     * A2 (docs/22 §5.2): built images with runtime scope; OS packages only
     * from the exposed list; images launchroom didn't build and unknown
     * scope only when known exploited.
     *
     * @return array{bool, string, FindingReason|null}
     */
    private static function runs(FindingFacts $facts): array
    {
        $kev = $facts->knownExploited;

        if ($facts->isSystemLevel()) {
            if (! ExposedPackages::isExposed($facts->ecosystem, $facts->name)) {
                return ExposedPackages::isTls($facts->name)
                    ? [false, 'HTTPS ends before requests reach the app', FindingReason::TlsAtEdge]
                    : [false, 'Operating system package', FindingReason::OsPackage];
            }

            if (! $facts->builtImage && ! $kev) {
                return [false, 'Part of the image, waiting for a fixed version from its maintainers', FindingReason::ThirdPartyImage];
            }

            return [true, 'Runs your app or handles its requests', null];
        }

        if ($facts->scope === 'dev') {
            return [false, $facts->lockfile !== null ? "Development dependency ({$facts->lockfile})" : 'Development dependency', FindingReason::Dev];
        }

        if ($facts->scope === 'client') {
            return [false, 'Only in browser code', FindingReason::Client];
        }

        if (! $facts->builtImage) {
            return $kev
                ? [true, 'Part of the image, and known to be exploited', null]
                : [false, 'Part of the image, waiting for a fixed version from its maintainers', FindingReason::ThirdPartyImage];
        }

        if ($facts->scope !== 'runtime') {
            if ($kev) {
                return [true, 'Scope unknown, but known to be exploited', null];
            }

            return $facts->presence === 'bundled'
                ? [false, 'In the app bundle; launchroom can’t tell if the server runs it', FindingReason::BundledUnknown]
                : [false, 'Scope unknown (no lockfile)', FindingReason::UnknownScope];
        }

        return [true, $facts->lockfile !== null ? "Runtime dependency ({$facts->lockfile})" : 'Runtime dependency', null];
    }

    private static function severityLabel(FindingFacts $facts, bool $severe): string
    {
        $score = $facts->cvssScore !== null ? ' (CVSS '.number_format($facts->cvssScore, 1).')' : '';

        return match (true) {
            $severe => $facts->severity->label().' severity'.$score,
            $facts->knownExploited => 'Known to be exploited',
            $facts->severity === Severity::Unknown => 'No severity published',
            default => $facts->severity->label().' severity'.$score,
        };
    }

    private static function impactLabel(FindingFacts $facts, bool $serious): string
    {
        $words = $facts->impact->words();

        return match (true) {
            $facts->impact->urgent() && $words !== null => 'Attackers could '.$words,
            $serious => 'Critical, with no published impact',
            $facts->knownExploited && $words !== null => "Attackers could {$words}, and it is known to be exploited",
            $facts->knownExploited => 'No published impact, but it is known to be exploited',
            $facts->impact === ImpactClass::DenialOfService => 'Can only crash or slow down the service',
            $words !== null => "Attackers could {$words}, but not run code or reach data",
            default => 'No published impact, and not critical',
        };
    }

    private static function check(string $rule, bool $passed, string $label): FindingCheckData
    {
        return new FindingCheckData($rule, $passed, $label);
    }
}
