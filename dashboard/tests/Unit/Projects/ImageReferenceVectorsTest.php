<?php

declare(strict_types=1);

use App\Services\Projects\ImageInspector;
use App\Support\Images\ImageReference;

/**
 * The image grammar New project uses to tell an image from a Git URL
 * (U04): the browser's `parseImageReference` and the server's
 * ImageReference::tryParse read the same vectors.
 */
dataset('image reference vectors', function (): array {
    /** @var list<array{input: string, canonical: string|null, start: string|null}> $vectors */
    $vectors = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/image-reference-vectors.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_map(static fn (array $vector): array => [$vector['input'], $vector['canonical']], $vectors);
});

it('parses image references like the browser does', function (string $input, ?string $canonical): void {
    expect(ImageReference::tryParse($input)?->canonical())->toBe($canonical);
})->with('image reference vectors');

it('suggests the usual web port an image declares', function (array $ports, ?int $expected): void {
    expect(ImageInspector::suggestedPort($ports))->toBe($expected);
})->with([
    'nginx' => [[80], 80],
    'web and tls' => [[80, 443], 80],
    'app port first' => [[22, 3000], 3000],
    'unusual only' => [[7700, 9100], 7700],
    'tls only' => [[443], 443],
    'tls and other' => [[443, 8443], 8443],
    'nothing declared' => [[], null],
]);

it('names the service after the image', function (string $image, string $name): void {
    $reference = ImageReference::tryParse($image);

    expect($reference)->not->toBeNull()
        ->and(ImageInspector::serviceName($reference))->toBe($name);
})->with([
    ['nginx:alpine', 'nginx'],
    ['ghcr.io/umami-software/umami:postgresql-latest', 'umami'],
    ['louislam/uptime-kuma:1', 'uptime-kuma'],
    ['registry.example.com/team/my_app:2', 'my-app'],
]);
