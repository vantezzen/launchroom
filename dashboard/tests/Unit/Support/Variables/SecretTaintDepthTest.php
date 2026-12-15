<?php

declare(strict_types=1);

use App\Support\Variables\SecretTaint;

/**
 * A chain A1 → A2 → … → A$length → PASSWORD (a secret) in one scope.
 *
 * @return array<string, array<string, array{secret: bool, references: list<string>}>>
 */
function taintChain(int $length): array
{
    $web = [];

    for ($i = 1; $i <= $length; $i++) {
        $web["A{$i}"] = ['secret' => false, 'references' => [$i === $length ? 'PASSWORD' : 'A'.($i + 1)]];
    }

    $web['PASSWORD'] = ['secret' => true, 'references' => []];
    $web['CLEAN'] = ['secret' => false, 'references' => ['A_MISSING']];

    return ['web' => $web];
}

test('a config chain of any length to a secret is tainted all the way (no depth cap fails open)', function (): void {
    $taint = new SecretTaint(taintChain(200));

    expect($taint->source('web', 'A1'))->toBe('web.PASSWORD')
        ->and($taint->taintedKeys('web'))->toHaveCount(201)
        ->and($taint->isTainted('web', 'CLEAN'))->toBeFalse();
});

test('a key first reached deep inside another chain is not remembered as clean', function (): void {
    // A1 is visited first; A40 (2 hops from the secret) is reached at depth 39 on the way.
    $taint = new SecretTaint(taintChain(41));

    expect($taint->isTainted('web', 'A1'))->toBeTrue()
        ->and($taint->isTainted('web', 'A40'))->toBeTrue()
        ->and($taint->isTainted('web', 'A41'))->toBeTrue();
});

test('cycles and missing references stay clean without looping', function (): void {
    $taint = new SecretTaint(['web' => [
        'A' => ['secret' => false, 'references' => ['B']],
        'B' => ['secret' => false, 'references' => ['A', 'GONE']],
        'C' => ['secret' => false, 'references' => ['A', 'S']],
        'S' => ['secret' => true, 'references' => []],
    ]]);

    expect($taint->isTainted('web', 'A'))->toBeFalse()
        ->and($taint->isTainted('web', 'B'))->toBeFalse()
        ->and($taint->source('web', 'C'))->toBe('web.S')
        ->and($taint->taintedKeys('web'))->toBe(['C', 'S']);
});
