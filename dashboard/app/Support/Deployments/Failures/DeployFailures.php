<?php

declare(strict_types=1);

namespace App\Support\Deployments\Failures;

use App\Data\Deployments\FailureExplanationData;
use App\Data\Protocol\V1\RequiredSecret;
use App\Enums\DeploymentFailureClass;
use App\Enums\FailureFixAction;
use App\Scheduling\PlacementFailed;

/**
 * The catalogue's entries for deployments launchroom stopped before
 * anything ran (D118): a secret the app needs that nobody set, and a new
 * version that has no server with room or permission to run it. Matched on
 * the typed facts the deployment recorded (`missingSecrets`, `shortGap`,
 * the memory numbers), else on launchroom's own wording.
 *
 * @phpstan-import-type Entry from FailureCatalogue
 */
final class DeployFailures
{
    /**
     * @return list<Entry>
     */
    public static function entries(): array
    {
        return [
            [
                'key' => 'missing_secret',
                'classes' => [DeploymentFailureClass::ConfigError],
                'hints' => [],
                'patterns' => [],
                'when' => static fn (FailureContext $c): bool => $c->missingSecrets !== [],
                'explain' => static fn (FailureMatch $m, FailureContext $c): FailureExplanationData => self::missingSecrets($c->missingSecrets),
            ],
            [
                'key' => 'short_gap',
                'classes' => [DeploymentFailureClass::PlacementError],
                'hints' => [],
                'patterns' => [],
                'when' => static fn (FailureContext $c): bool => $c->shortGap === 'ask',
                'explain' => static fn (FailureMatch $m, FailureContext $c): FailureExplanationData => new FailureExplanationData(
                    key: 'short_gap',
                    title: "{$c->serverName()} has room for one copy",
                    cause: 'An update starts the new version next to the current one and switches over once it is healthy. That needs memory for two copies'
                        .($c->freeMb === null ? '.' : ', and '.$c->serverName(false).' has '.PlacementFailed::mb(max(0, $c->freeMb)).' left.'),
                    fix: 'Apply with a short gap: the current copy stops first and the new one starts in its place, usually a few seconds offline. Or free memory on the server and deploy again.',
                    action: FailureFixAction::ShortGap,
                    params: array_filter(['serverName' => $c->server]),
                ),
            ],
            [
                'key' => 'not_enough_memory',
                'classes' => [DeploymentFailureClass::PlacementError],
                'hints' => [],
                'patterns' => ['/isn.t enough free memory/'],
                'when' => static fn (FailureContext $c): bool => $c->needMb !== null,
                'explain' => static fn (FailureMatch $m, FailureContext $c): FailureExplanationData => new FailureExplanationData(
                    key: 'not_enough_memory',
                    title: $c->server === null ? 'Not enough free memory' : "Not enough free memory on {$c->server}",
                    cause: $c->needMb === null || $c->freeMb === null
                        ? 'No server that may run this service has enough free memory for it right now.'
                        : 'One copy needs about '.PlacementFailed::mb($c->needMb).', and the most any server has left is '.PlacementFailed::mb(max(0, $c->freeMb)).'.',
                    fix: 'Stop or hibernate a service you don’t need, or add a server, then deploy again. Nothing changed for the version that is running.',
                ),
            ],
            [
                'key' => 'no_runtime_server',
                'classes' => [DeploymentFailureClass::PlacementError],
                'hints' => [],
                'patterns' => ['/no approved server with the runtime role/'],
                'explain' => static fn (): FailureExplanationData => new FailureExplanationData(
                    key: 'no_runtime_server',
                    title: 'No server runs apps yet',
                    cause: 'None of your servers is allowed to run apps, so the new version has nowhere to start.',
                    fix: 'Turn on Run apps for a server on its Settings tab, or add a server.',
                ),
            ],
            [
                'key' => 'no_eligible_server',
                'classes' => [DeploymentFailureClass::PlacementError],
                'hints' => [],
                'patterns' => ['/placement constraints \((.+)\)\. Change/s'],
                'explain' => static fn (FailureMatch $m): FailureExplanationData => new FailureExplanationData(
                    key: 'no_eligible_server',
                    title: 'No server may run this service',
                    cause: $m->firstGroup() === '' ? 'Every server is ruled out by where this service may run.' : 'Every server is ruled out: '.$m->firstGroup().'.',
                    fix: 'Change where it may run in its Scaling settings, or the servers’ labels and settings.',
                    action: FailureFixAction::OpenSetting,
                    params: ['section' => 'scaling', 'label' => 'Scaling', 'field' => 'placement'],
                ),
            ],
            [
                'key' => 'volume_server_unavailable',
                'classes' => [DeploymentFailureClass::PlacementError],
                'hints' => [],
                'patterns' => ['/holding this service.s volume is not available/'],
                'explain' => static fn (): FailureExplanationData => new FailureExplanationData(
                    key: 'volume_server_unavailable',
                    title: 'The server with this service’s data is offline',
                    cause: 'A service with data stays on the server that holds its volume, and that server isn’t online.',
                    fix: 'Bring the server back online. If the data is on network storage or a disk you can attach elsewhere, move it to another server. Otherwise restore from a backup on another server.',
                ),
            ],
            [
                'key' => 'previous_not_stopped',
                'classes' => [DeploymentFailureClass::RuntimeError],
                'hints' => [],
                'patterns' => ['/previous version did not stop in time/'],
                'explain' => static fn (): FailureExplanationData => new FailureExplanationData(
                    key: 'previous_not_stopped',
                    title: 'The previous version didn’t stop in time',
                    cause: 'launchroom never runs two copies on the same data, so the new version waited for the old one to stop, and it didn’t.',
                    fix: 'Deploy again. If it keeps happening, check the server: it may be slow to stop containers.',
                ),
            ],
        ];
    }

    /**
     * @param  list<RequiredSecret>  $missing
     */
    private static function missingSecrets(array $missing): FailureExplanationData
    {
        $names = array_map(static fn (RequiredSecret $secret): string => $secret->name, $missing);
        $last = (string) array_pop($names);
        $list = $names === [] ? $last : implode(', ', $names).' and '.$last;
        $one = count($missing) === 1;

        return new FailureExplanationData(
            key: 'missing_secret',
            title: $one ? "{$list} is missing" : count($missing).' secrets are missing',
            // What each one is (the build's reason) shows under its field.
            cause: "The app needs {$list} to start. ".($one ? 'It isn’t set for this environment.' : 'They aren’t set for this environment.'),
            fix: $one
                ? 'Paste its value here. launchroom saves it as a secret and deploys again.'
                : 'Paste their values here. launchroom saves them as secrets and deploys again.',
            action: FailureFixAction::ProvideSecrets,
            params: ['name' => $missing[0]->name ?? ''],
            secrets: $missing,
        );
    }
}
