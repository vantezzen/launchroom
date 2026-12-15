<?php

declare(strict_types=1);

use App\Data\Specs\VariableSpec;
use App\Data\Variables\VariableTargetRow;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Variable;
use App\Services\Variables\VariableStore;
use App\Support\Variables\GeneratedValues;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

beforeEach(fn () => Projects::useTestKek());

/**
 * A browser-inlined row holding a derived credential, saved before derived
 * credentials became secrets (the migration leaves those as they are).
 */
function legacyInlinedServiceKey(DeploymentUi $world): Variable
{
    $variable = $world->variable('NEXT_PUBLIC_SERVICE_KEY', '${{ jwt("anon", JWT_SECRET) }}');
    DB::table('variables')->where('id', $variable->id)->update(['generator' => 'jwt("service_role",JWT_SECRET)']);

    return $variable->refresh();
}

test('re-signing a legacy browser-inlined derived row after its signing key changes keeps it as it was', function (): void {
    $world = DeploymentUi::make();
    $signing = $world->variable('JWT_SECRET', str_repeat('j', 48), VariableType::Secret);
    $legacy = legacyInlinedServiceKey($world);
    $store = resolve(VariableStore::class);

    $store->write($world->project, fn () => $store->updateValue($world->project, $signing, str_repeat('k', 48)));

    $legacy->refresh();
    expect($legacy->type)->toBe(VariableType::Config)
        ->and($legacy->version)->toBe(2)
        ->and(GeneratedValues::jwtRole($legacy->generator))->toBe('service_role');

    // Writing one by hand is still refused.
    expect(fn () => $store->write($world->project, fn () => $store->updateValue($world->project, $legacy, '${{ jwt("service_role", JWT_SECRET) }}')))
        ->toThrow(DomainRuleViolation::class);
});

test('copies turn derived config rows into secrets and keep legacy browser-inlined ones', function (): void {
    $world = DeploymentUi::make();
    $world->variable('JWT_SECRET', str_repeat('j', 48), VariableType::Secret);
    $store = resolve(VariableStore::class);
    $targets = [VariableTargetRow::environment($world->production->id)];

    $inlined = $store->copy($world->project, $world->web, 'NEXT_PUBLIC_SERVICE_KEY', '${{ jwt("service_role", JWT_SECRET) }}', VariableType::Config, $targets);
    $plain = $store->copy($world->project, $world->web, 'SERVICE_KEY', '${{ jwt("service_role", JWT_SECRET) }}', VariableType::Config, $targets);

    expect($inlined->type)->toBe(VariableType::Config)
        ->and($plain->type)->toBe(VariableType::Secret);
});

test('putting back a revision that recorded a derived credential as config keeps it a secret', function (): void {
    $world = DeploymentUi::make();
    $world->variable('JWT_SECRET', str_repeat('j', 48), VariableType::Secret);
    $derived = $world->variable('SERVICE_KEY', '${{ jwt("service_role", JWT_SECRET) }}');
    $anon = $world->variable('ANON_KEY', '${{ jwt("anon", JWT_SECRET) }}');
    $store = resolve(VariableStore::class);
    $spec = static fn (Variable $variable): VariableSpec => new VariableSpec(
        id: $variable->public_id,
        key: $variable->key,
        type: VariableType::Config,
        version: $variable->version,
        exposure: VariableExposure::classify($variable->key),
        ciphertext: $variable->value,
    );

    expect($derived->type)->toBe(VariableType::Secret);

    $store->restore($derived, $spec($derived));
    expect($derived->refresh()->type)->toBe(VariableType::Secret);

    $store->restoreAsNewVersion($world->project, $derived, $spec($derived));
    expect($derived->refresh()->type)->toBe(VariableType::Secret);

    $store->restore($anon, $spec($anon));
    expect($anon->refresh()->type)->toBe(VariableType::Config);
});
