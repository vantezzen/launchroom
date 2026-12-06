<?php

declare(strict_types=1);

use App\Enums\Security\AutoFixState;
use App\Enums\Security\SecurityPatchStatus;
use App\Support\Security\AutoFix;
use App\Support\Security\AutoFixFacts;
use Carbon\CarbonImmutable;

/*
| What an automatic security fix covers (D140, docs/22 §5.7): one predicate
| for the level rules (A9) and the build side. Table-driven: every gap, the
| recorded outcomes and the time limits.
*/

/**
 * @param  array<string, mixed>  $overrides
 */
function autoFixFacts(array $overrides = []): AutoFixFacts
{
    return new AutoFixFacts(...[
        'enabled' => true,
        'builtImage' => true,
        'dockerfile' => false,
        'ecosystem' => 'npm',
        'name' => 'nanoid',
        'scope' => 'runtime',
        'version' => '3.3.6',
        'fixedVersion' => '3.3.8',
        'now' => CarbonImmutable::parse('2026-12-06 12:00:00'),
        ...$overrides,
    ]);
}

test('what launchroom expects to patch and why it doesn’t', function (array $overrides, AutoFixState $state, string $label): void {
    $coverage = AutoFix::coverage(autoFixFacts($overrides));

    expect($coverage->state)->toBe($state)
        ->and($coverage->label)->toBe($label)
        ->and($coverage->covers())->toBe($state->covers());
})->with([
    'a runtime npm package in the same major line' => [[], AutoFixState::Expected, 'Security updates will update it to 3.3.8 automatically'],
    'a Composer package' => [['ecosystem' => 'packagist', 'name' => 'laravel/framework', 'version' => '12.1.0', 'fixedVersion' => '12.1.3'], AutoFixState::Expected, 'Security updates will update it to 12.1.3 automatically'],
    'the Node.js runtime' => [['ecosystem' => 'binary', 'name' => 'node', 'scope' => 'unknown', 'version' => '24.22.2', 'fixedVersion' => '24.22.3'], AutoFixState::Expected, 'Security updates will update it to 24.22.3 automatically'],
    'Python' => [['ecosystem' => 'binary', 'name' => 'python', 'scope' => 'unknown', 'version' => '3.12.3', 'fixedVersion' => '3.12.4'], AutoFixState::Expected, 'Security updates will update it to 3.12.4 automatically'],
    'Go’s standard library' => [['ecosystem' => 'go', 'name' => 'stdlib', 'scope' => 'runtime', 'version' => 'go1.22.3', 'fixedVersion' => 'go1.22.5'], AutoFixState::Expected, 'Security updates will update it to go1.22.5 automatically'],
    'PHP: a rebuild brings the newest image of its minor line' => [['ecosystem' => 'binary', 'name' => 'php', 'scope' => 'unknown', 'version' => '8.4.21', 'fixedVersion' => '8.4.26'], AutoFixState::Expected, 'Security updates will rebuild it on the newest image, which brings 8.4.26 or newer'],
    'PHP: a fix on a newer minor' => [['ecosystem' => 'binary', 'name' => 'php', 'scope' => 'unknown', 'version' => '8.3.14', 'fixedVersion' => '8.4.1'], AutoFixState::None, 'The fix needs a minor update (8.3.14 to 8.4.1)'],
    'FrankenPHP: every image carries the newest release of its major line' => [['ecosystem' => 'binary', 'name' => 'frankenphp', 'scope' => 'unknown', 'version' => '1.4.0', 'fixedVersion' => '1.11.2'], AutoFixState::Expected, 'Security updates will rebuild it on the newest image, which brings 1.11.2 or newer'],
    'a runtime fix on a newer minor' => [['ecosystem' => 'binary', 'name' => 'node', 'scope' => 'unknown', 'version' => '22.11.0', 'fixedVersion' => '22.12.0'], AutoFixState::None, 'The fix needs a minor update (22.11.0 to 22.12.0)'],
    'a version launchroom can’t name' => [['version' => '3.3', 'fixedVersion' => '3.3.8'], AutoFixState::None, 'launchroom can’t read 3.3 as a release version'],
    'switch off' => [['enabled' => false], AutoFixState::None, 'Security updates are off for this service'],
    'built from a Dockerfile' => [['dockerfile' => true], AutoFixState::None, 'Built from your Dockerfile, which launchroom doesn’t change'],
    'an image launchroom didn’t build' => [['builtImage' => false], AutoFixState::None, 'Comes with the image, so its maintainers ship the fix'],
    'no fixed version' => [['fixedVersion' => null], AutoFixState::None, 'No fixed version to update to yet'],
    'a major update' => [['version' => '14.2.30', 'fixedVersion' => '15.5.24'], AutoFixState::None, 'The fix needs a major update (14.2.30 to 15.5.24)'],
    'a 0.x minor update' => [['version' => '0.21.4', 'fixedVersion' => '0.22.0'], AutoFixState::None, 'The fix needs a major update (0.21.4 to 0.22.0)'],
    'a 0.x patch' => [['version' => '0.21.4', 'fixedVersion' => '0.21.7'], AutoFixState::Expected, 'Security updates will update it to 0.21.7 automatically'],
    'an ecosystem the build side can’t patch' => [['ecosystem' => 'pypi', 'name' => 'django'], AutoFixState::None, 'launchroom can’t update pypi packages automatically yet'],
    'a dev dependency' => [['scope' => 'dev'], AutoFixState::None, 'launchroom only updates packages the app runs'],
    'an OS package' => [['ecosystem' => 'deb', 'name' => 'libssl3', 'scope' => 'unknown'], AutoFixState::None, 'Comes with the base image, so it needs a new build'],
]);

test('a recorded attempt decides over the prediction', function (?SecurityPatchStatus $patch, string $started, AutoFixState $state): void {
    $coverage = AutoFix::coverage(autoFixFacts([
        'patch' => $patch,
        'patchStartedAt' => CarbonImmutable::parse($started),
        'patchTo' => '3.3.8',
        // a gap no longer matters once an attempt exists
        'enabled' => false,
    ]));

    expect($coverage->state)->toBe($state);
})->with([
    'pending' => [SecurityPatchStatus::Pending, '2026-12-06 08:00:00', AutoFixState::Pending],
    'pending for more than a day' => [SecurityPatchStatus::Pending, '2026-12-05 11:00:00', AutoFixState::Stalled],
    'failed' => [SecurityPatchStatus::Failed, '2026-12-06 08:00:00', AutoFixState::Failed],
    'deployed, but the version is still live' => [SecurityPatchStatus::Deployed, '2026-12-06 08:00:00', AutoFixState::Failed],
]);

test('an expected fix that never starts stops covering after an hour', function (string $since, AutoFixState $state): void {
    expect(AutoFix::coverage(autoFixFacts(['expectedSince' => CarbonImmutable::parse($since)]))->state)->toBe($state);
})->with([
    'just now' => ['2026-12-06 11:30:00', AutoFixState::Expected],
    'two hours ago' => ['2026-12-06 10:00:00', AutoFixState::Stalled],
]);

test('the release line of a version', function (string $version, ?string $line): void {
    expect(AutoFix::line($version))->toBe($line);
})->with([
    ['24.22.2', '24'], ['v1.4.0', '1'], ['0.21.4', '0.21'], ['0', '0.0'], ['UNKNOWN', null],
]);
