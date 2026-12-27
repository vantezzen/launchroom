<?php

declare(strict_types=1);

use App\Enums\Security\AutoFixState;
use App\Enums\Security\FindingLevel;
use App\Enums\Security\FindingReason;
use App\Enums\Security\ImpactClass;
use App\Enums\Security\Severity;
use App\Support\Security\AutoFixCoverage;
use App\Support\Security\FindingFacts;
use App\Support\Security\FindingRules;
use App\Support\Security\Impact;

/*
| The outcome rules of docs/22 §5.2 (D140) as tables: one case per rule
| A1–A6, A8 and A9 and per reason code, every impact class, the
| known-exploited lifts and what they never lift, and what an automatic fix
| covers.
*/

/**
 * @param  array<string, mixed>  $overrides
 */
function findingFacts(array $overrides = []): FindingFacts
{
    return new FindingFacts(...[
        'ecosystem' => 'npm',
        'name' => 'lodash',
        'kind' => 'library',
        'scope' => 'runtime',
        'presence' => 'installed',
        'builtImage' => true,
        'preview' => false,
        'public' => true,
        'severity' => Severity::Critical,
        'cvssScore' => 9.8,
        'fixed' => true,
        'attackVector' => 'N',
        'knownExploited' => false,
        'fixedVersion' => '4.17.21',
        'domain' => 'shop.example.com',
        'lockfile' => 'pnpm-lock.yaml',
        'impact' => ImpactClass::CodeExecution,
        ...$overrides,
    ]);
}

test('a runtime dependency with a fixed, network-reachable critical advisory in a public service needs action', function (): void {
    $verdict = FindingRules::evaluate(findingFacts());

    expect($verdict->level)->toBe(FindingLevel::ActionNeeded)
        ->and($verdict->reasons)->toBe([])
        ->and(array_column($verdict->checks, 'passed'))->toBe([true, true, true, true, true, true, true])
        ->and(array_column($verdict->checks, 'label'))->toBe([
            'In a live deployment outside previews',
            'Runtime dependency (pnpm-lock.yaml)',
            'Critical severity (CVSS 9.8)',
            'Fixed in 4.17.21',
            'Can be triggered over the network',
            'Public on shop.example.com',
            'Attackers could run code on the server',
        ]);
});

test('each rule keeps a finding at "Other findings" with its reason', function (array $overrides, FindingReason $reason): void {
    $verdict = FindingRules::evaluate(findingFacts($overrides));

    expect($verdict->level)->toBe(FindingLevel::WorthKnowing)
        ->and($verdict->reasons[0])->toBe($reason);
})->with([
    'A1 preview' => [['preview' => true], FindingReason::Preview],
    'A2a dev scope' => [['scope' => 'dev'], FindingReason::Dev],
    'A2a browser code' => [['scope' => 'client', 'presence' => 'bundled'], FindingReason::Client],
    'A2c bundled, unknown scope' => [['scope' => 'unknown', 'presence' => 'bundled'], FindingReason::BundledUnknown],
    'A2c unknown scope' => [['scope' => 'unknown'], FindingReason::UnknownScope],
    'A2c image launchroom did not build' => [['builtImage' => false, 'scope' => 'unknown'], FindingReason::ThirdPartyImage],
    'A2b OS library off the exposed list' => [['ecosystem' => 'deb', 'name' => 'libc6', 'kind' => 'os'], FindingReason::OsPackage],
    'A2b OpenSSL: TLS ends at the edge' => [['ecosystem' => 'deb', 'name' => 'libssl3', 'kind' => 'os'], FindingReason::TlsAtEdge],
    'A2c exposed OS package of a third-party image' => [['ecosystem' => 'deb', 'name' => 'nodejs', 'kind' => 'runtime', 'builtImage' => false], FindingReason::ThirdPartyImage],
    'A3 medium severity' => [['severity' => Severity::Medium, 'cvssScore' => 5.3], FindingReason::LowSeverity],
    'A3 no severity published' => [['severity' => Severity::Unknown, 'cvssScore' => null], FindingReason::SeverityUnknown],
    'A4 no fix yet' => [['fixed' => false, 'fixedVersion' => null], FindingReason::NoFix],
    'A5 local vector' => [['attackVector' => 'L'], FindingReason::LocalVector],
    'A5 physical vector' => [['attackVector' => 'P'], FindingReason::LocalVector],
    'A6 no public domain' => [['public' => false, 'domain' => null], FindingReason::NotPublic],
]);

test('the GHSA label wins over a higher CVSS score', function (): void {
    // Severity is resolved label-first (docs/22 §4.5): Moderate stays moderate.
    $verdict = FindingRules::evaluate(findingFacts(['severity' => Severity::Medium, 'cvssScore' => 7.5]));

    expect($verdict->level)->toBe(FindingLevel::WorthKnowing)
        ->and($verdict->reasons)->toBe([FindingReason::LowSeverity]);
});

test('adjacent network vectors and missing vectors count as reachable', function (?string $vector): void {
    expect(FindingRules::evaluate(findingFacts(['attackVector' => $vector]))->level)->toBe(FindingLevel::ActionNeeded);
})->with(['A', null]);

test('known exploited lifts the third-party, unknown scope, severity, fix, vector and exposure rules', function (array $overrides): void {
    $verdict = FindingRules::evaluate(findingFacts([...$overrides, 'knownExploited' => true]));

    expect($verdict->level)->toBe(FindingLevel::ActionNeeded)->and($verdict->reasons)->toBe([]);
})->with([
    'A2c image launchroom did not build' => [['builtImage' => false, 'scope' => 'unknown']],
    'A2c unknown scope' => [['scope' => 'unknown', 'presence' => 'bundled']],
    'A2c exposed OS package of a third-party image' => [['ecosystem' => 'deb', 'name' => 'nginx', 'kind' => 'runtime', 'builtImage' => false]],
    'A3 low severity' => [['severity' => Severity::Low, 'cvssScore' => 3.1]],
    'A4 no fix' => [['fixed' => false, 'fixedVersion' => null]],
    'A5 local vector' => [['attackVector' => 'L']],
    'A6 not public' => [['public' => false, 'domain' => null]],
    'all of them at once' => [['builtImage' => false, 'scope' => 'unknown', 'severity' => Severity::Unknown, 'cvssScore' => null, 'fixed' => false, 'attackVector' => 'L', 'public' => false]],
]);

test('known exploited never lifts a preview, dev or browser scope, or an unexposed OS package', function (array $overrides, FindingReason $reason): void {
    $verdict = FindingRules::evaluate(findingFacts([...$overrides, 'knownExploited' => true]));

    expect($verdict->level)->toBe(FindingLevel::WorthKnowing)->and($verdict->reasons)->toBe([$reason]);
})->with([
    'A1 preview' => [['preview' => true], FindingReason::Preview],
    'dev scope' => [['scope' => 'dev'], FindingReason::Dev],
    'browser code' => [['scope' => 'client'], FindingReason::Client],
    'OS library' => [['ecosystem' => 'apk', 'name' => 'zlib', 'kind' => 'os'], FindingReason::OsPackage],
    'OpenSSL' => [['ecosystem' => 'deb', 'name' => 'openssl', 'kind' => 'os'], FindingReason::TlsAtEdge],
]);

test('runtimes found as binaries and Go stdlib are judged by the exposed list', function (string $ecosystem, string $name, FindingLevel $level): void {
    expect(FindingRules::evaluate(findingFacts(['ecosystem' => $ecosystem, 'name' => $name, 'kind' => 'runtime']))->level)->toBe($level);
})->with([
    ['binary', 'node', FindingLevel::ActionNeeded],
    ['go', 'stdlib', FindingLevel::ActionNeeded],
    ['deb', 'python3.11', FindingLevel::ActionNeeded],
    ['deb', 'php8.3-fpm', FindingLevel::ActionNeeded],
    ['deb', 'openjdk-17-jre-headless', FindingLevel::ActionNeeded],
    ['binary', 'busybox', FindingLevel::WorthKnowing],
]);

test('every failing rule is listed in order, the first is shown', function (): void {
    $verdict = FindingRules::evaluate(findingFacts(['scope' => 'dev', 'severity' => Severity::Low, 'fixed' => false, 'public' => false]));

    expect($verdict->reasons)->toBe([FindingReason::Dev, FindingReason::LowSeverity, FindingReason::NoFix, FindingReason::NotPublic])
        ->and($verdict->checks[1]->toArray())->toBe(['rule' => 'A2', 'passed' => false, 'label' => 'Development dependency (pnpm-lock.yaml)']);
});

test('only code execution, access bypass, injection that reaches data and data disclosure are urgent', function (ImpactClass $impact, FindingLevel $level, ?FindingReason $reason): void {
    $verdict = FindingRules::evaluate(findingFacts(['impact' => $impact, 'severity' => Severity::High, 'cvssScore' => 7.5]));

    expect($verdict->level)->toBe($level)
        ->and($verdict->reasons)->toBe($reason instanceof FindingReason ? [$reason] : [])
        ->and($verdict->checks[array_key_last($verdict->checks)]->rule)->toBe('A8');
})->with([
    'code execution' => [ImpactClass::CodeExecution, FindingLevel::ActionNeeded, null],
    'SQL and NoSQL injection' => [ImpactClass::DatabaseAccess, FindingLevel::ActionNeeded, null],
    'authentication or authorization bypass' => [ImpactClass::AccessBypass, FindingLevel::ActionNeeded, null],
    'requests from the server (SSRF)' => [ImpactClass::ServerRequests, FindingLevel::ActionNeeded, null],
    'reading files' => [ImpactClass::FileRead, FindingLevel::ActionNeeded, null],
    'data disclosure' => [ImpactClass::DataDisclosure, FindingLevel::ActionNeeded, null],
    'request smuggling' => [ImpactClass::RequestSmuggling, FindingLevel::WorthKnowing, FindingReason::LimitedImpact],
    'prototype pollution' => [ImpactClass::ObjectTampering, FindingLevel::WorthKnowing, FindingReason::LimitedImpact],
    'cache poisoning' => [ImpactClass::CachePoisoning, FindingLevel::WorthKnowing, FindingReason::LimitedImpact],
    'cross-site scripting' => [ImpactClass::ScriptInjection, FindingLevel::WorthKnowing, FindingReason::LimitedImpact],
    'open redirect' => [ImpactClass::OpenRedirect, FindingLevel::WorthKnowing, FindingReason::LimitedImpact],
    'denial of service' => [ImpactClass::DenialOfService, FindingLevel::WorthKnowing, FindingReason::DenialOfService],
    'no mapped CWE, high' => [ImpactClass::Unknown, FindingLevel::WorthKnowing, FindingReason::ImpactUnknown],
]);

test('every impact class is covered by the table above', function (): void {
    expect(ImpactClass::cases())->toHaveCount(13)
        ->and(array_map(static fn (ImpactClass $c): bool => $c->urgent(), ImpactClass::cases()))
        ->toBe([true, true, true, true, true, true, false, false, false, false, false, false, false]);
});

test('severity alone never makes a finding urgent: a critical denial of service stays quiet', function (): void {
    $verdict = FindingRules::evaluate(findingFacts(['impact' => ImpactClass::DenialOfService, 'severity' => Severity::Critical, 'cvssScore' => 9.8]));

    expect($verdict->level)->toBe(FindingLevel::WorthKnowing)
        ->and($verdict->reasons)->toBe([FindingReason::DenialOfService])
        ->and($verdict->checks[array_key_last($verdict->checks)]->label)->toBe('Can only crash or slow down the service');
});

test('an advisory without a mapped CWE is urgent only when it is critical', function (Severity $severity, FindingLevel $level): void {
    expect(FindingRules::evaluate(findingFacts(['impact' => ImpactClass::Unknown, 'severity' => $severity]))->level)->toBe($level);
})->with([
    'critical' => [Severity::Critical, FindingLevel::ActionNeeded],
    'high' => [Severity::High, FindingLevel::WorthKnowing],
]);

test('known exploited lifts the impact rule for every class', function (ImpactClass $impact): void {
    $verdict = FindingRules::evaluate(findingFacts(['impact' => $impact, 'knownExploited' => true, 'severity' => Severity::Medium]));

    expect($verdict->level)->toBe(FindingLevel::ActionNeeded)->and($verdict->reasons)->toBe([]);
})->with(array_map(static fn (ImpactClass $c): array => [$c], ImpactClass::cases()));

test('an automatic fix that covers a finding makes it "Fixing automatically", one that failed falls back to the rules', function (AutoFixState $state, array $overrides, FindingLevel $level): void {
    $verdict = FindingRules::evaluate(findingFacts([...$overrides, 'autoFix' => new AutoFixCoverage($state, 'label')]));
    $a9 = $verdict->checks[array_key_last($verdict->checks)];

    expect($verdict->level)->toBe($level)
        ->and($a9->rule)->toBe('A9')
        ->and($a9->passed)->toBe(! $state->covers());
})->with([
    'urgent, expected' => [AutoFixState::Expected, [], FindingLevel::Fixing],
    'urgent, pending' => [AutoFixState::Pending, [], FindingLevel::Fixing],
    'urgent, failed' => [AutoFixState::Failed, [], FindingLevel::ActionNeeded],
    'urgent, stalled' => [AutoFixState::Stalled, [], FindingLevel::ActionNeeded],
    'urgent, nothing patches it' => [AutoFixState::None, [], FindingLevel::ActionNeeded],
    'known exploited, pending' => [AutoFixState::Pending, ['knownExploited' => true], FindingLevel::Fixing],
    'known exploited, failed' => [AutoFixState::Failed, ['knownExploited' => true], FindingLevel::ActionNeeded],
    'denial of service, pending' => [AutoFixState::Pending, ['impact' => ImpactClass::DenialOfService], FindingLevel::Fixing],
    'denial of service, failed' => [AutoFixState::Failed, ['impact' => ImpactClass::DenialOfService], FindingLevel::WorthKnowing],
    'dev dependency, failed' => [AutoFixState::Failed, ['scope' => 'dev'], FindingLevel::WorthKnowing],
]);

test('CWEs map to the most serious impact class', function (array $cwes, ImpactClass $class): void {
    expect(Impact::classify($cwes))->toBe($class);
})->with([
    'command injection' => [['CWE-78'], ImpactClass::CodeExecution],
    'deserialization' => [['CWE-502'], ImpactClass::CodeExecution],
    'SQL injection' => [['CWE-89'], ImpactClass::DatabaseAccess],
    'missing authorization' => [['CWE-862'], ImpactClass::AccessBypass],
    'improper signature check' => [['cwe-347'], ImpactClass::AccessBypass],
    'SSRF' => [['CWE-918'], ImpactClass::ServerRequests],
    'path traversal' => [['CWE-22'], ImpactClass::FileRead],
    'XXE' => [['CWE-611'], ImpactClass::FileRead],
    'information exposure' => [['CWE-200'], ImpactClass::DataDisclosure],
    'request smuggling' => [['CWE-444'], ImpactClass::RequestSmuggling],
    'prototype pollution' => [['CWE-1321'], ImpactClass::ObjectTampering],
    'cache poisoning' => [['CWE-524'], ImpactClass::CachePoisoning],
    'XSS' => [['CWE-79'], ImpactClass::ScriptInjection],
    'open redirect' => [['CWE-601'], ImpactClass::OpenRedirect],
    'resource exhaustion' => [['CWE-400'], ImpactClass::DenialOfService],
    'ReDoS' => [['CWE-1333'], ImpactClass::DenialOfService],
    'allocation without limits' => [['CWE-770'], ImpactClass::DenialOfService],
    'uncontrolled recursion' => [['CWE-674'], ImpactClass::DenialOfService],
    'excessive iteration' => [['CWE-834'], ImpactClass::DenialOfService],
    'DoS and code execution: the worst wins' => [['CWE-400', 'CWE-94'], ImpactClass::CodeExecution],
    'improper input validation says nothing' => [['CWE-20'], ImpactClass::Unknown],
    'no CWE' => [[], ImpactClass::Unknown],
    'unmapped next to a mapped one' => [['CWE-20', 'CWE-1333'], ImpactClass::DenialOfService],
]);
