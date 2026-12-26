<?php

declare(strict_types=1);

use App\Support\Html\PageMeta;

test('the title and the share image are read as text and an absolute https URL', function (): void {
    $meta = PageMeta::parse('<html><head><title> Shop &amp; more
        <b>x</b></title><meta property="og:image" content="/og.png"></head></html>', 'https://shop.example.com/en/');

    expect($meta->title)->toBe('Shop & more <b>x</b>')
        ->and($meta->image)->toBe('https://shop.example.com/og.png');
});

test('http, data and javascript share images are ignored; og:title stands in for a missing title', function (string $content): void {
    $meta = PageMeta::parse('<meta property="og:title" content="Shop"><meta property="og:image" content="'.$content.'">', 'https://shop.example.com/');

    expect($meta->image)->toBeNull()
        ->and($meta->title)->toBe('Shop');
})->with(['http://shop.example.com/og.png', 'data:image/png;base64,AAAA', 'javascript:alert(1)']);
