<?php

declare(strict_types=1);

use App\Services\Crypto\Signer;
use App\Services\Daemon\ParsedSignature;
use App\Services\Daemon\ResponseBinding;
use App\Services\Daemon\SignedRequest;
use Tests\Support\ProtocolSchemas;
use Tests\Support\ResponseSignature;

/**
 * @return array<string, mixed>
 */
function responseVectors(): array
{
    return json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/signing/response.json'), true, flags: JSON_THROW_ON_ERROR);
}

test('the signer reproduces the valid response vector', function (): void {
    $vector = responseVectors();
    $signer = Signer::fromSeed($vector['kid'], (string) base64_decode($vector['privateKeySeed'], true));
    $valid = collect($vector['cases'])->firstWhere('name', 'valid');

    expect($signer->publicKey())->toBe($vector['publicKey'])
        ->and($signer->signatureHeader($valid['body']))->toBe($valid['header']);
});

test('every response case verifies to its expected result', function (): void {
    $vector = responseVectors();

    foreach ($vector['cases'] as $case) {
        expect(ResponseSignature::verify($case['header'], $case['body'], [$vector['kid'] => $vector['publicKey']]))
            ->toBe($case['valid'], $case['name']);
    }
});

test('signers never leak key material through debug output or serialization', function (): void {
    $signer = Signer::fromSeed('cp-x', random_bytes(32));

    expect($signer->__debugInfo())->toBe(['kid' => 'cp-x', 'secretKey' => '[redacted]'])
        ->and(fn (): string => serialize($signer))->toThrow(LogicException::class);
});

/**
 * The binding a verified request with these components would record.
 *
 * @param  array{method: string, path: string, query: string, keyId: string, nonce: string}  $b
 */
function bindingOf(array $b, bool $asked = true): ?ResponseBinding
{
    $target = $b['path'].($b['query'] === '?' ? '' : $b['query']);

    return ResponseBinding::requested($asked ? ResponseBinding::V1 : null, new SignedRequest($b['method'], $target, [], ''), new ParsedSignature($b['keyId'], $b['nonce'], '', ''));
}

test('the signer reproduces the bound response vector', function (): void {
    $vector = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/signing/response-bound.json'), true, flags: JSON_THROW_ON_ERROR);
    $signer = Signer::fromSeed($vector['kid'], (string) base64_decode($vector['privateKeySeed'], true));
    $binding = bindingOf($vector['binding']);

    expect($binding)->toBeInstanceOf(ResponseBinding::class)
        ->and($binding?->message($vector['body']))->toBe($vector['message'])
        ->and($binding instanceof ResponseBinding ? $signer->boundSignatureHeader($binding, $vector['body']) : null)->toBe($vector['header']);

    foreach ($vector['cases'] as $case) {
        expect(ResponseSignature::verifyBound($case['header'], $case['body'], $case['binding'], [$vector['kid'] => $vector['publicKey']]))
            ->toBe($case['valid'], $case['name']);
    }
});

test('a binding is only recorded when launchroomd asked for one and every part is one line', function (): void {
    $good = ['method' => 'GET', 'path' => '/daemon/v1/state', 'query' => '?have=1', 'keyId' => 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK', 'nonce' => 'bGF1bmNocm9vbS1ub25jZQ'];

    expect(bindingOf($good))->not->toBeNull()
        ->and(bindingOf($good, asked: false))->toBeNull()
        ->and(bindingOf([...$good, 'path' => "/daemon/v1/state\nx"]))->toBeNull()
        ->and(bindingOf([...$good, 'nonce' => 'short']))->toBeNull()
        ->and(bindingOf([...$good, 'keyId' => 'srv-1']))->toBeNull();
});
