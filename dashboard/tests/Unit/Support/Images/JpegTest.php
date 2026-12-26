<?php

declare(strict_types=1);

use App\Support\Images\InvalidImage;
use App\Support\Images\Jpeg;
use App\Support\Images\PreviewImage;

function jpegSegment(int $marker, string $data): string
{
    return "\xFF".chr($marker).pack('n', strlen($data) + 2).$data;
}

function sampleJpeg(int $width = 2, int $height = 1, string $frame = "\xC0"): string
{
    return "\xFF\xD8"
        .jpegSegment(0xE1, "Exif\x00\x00evil-gps")
        .jpegSegment(0xFE, 'comment <script>')
        .jpegSegment(0xDB, "\x00".str_repeat("\x01", 64))
        .jpegSegment(ord($frame), "\x08".pack('nn', $height, $width)."\x01\x01\x11\x00")
        .jpegSegment(0xC4, "\x00".str_repeat("\x00", 15)."\x00")
        .jpegSegment(0xDA, "\x01\x01\x00\x00\x3F\x00")
        ."\x12\xFF\x00\x34\xFF\xD0\x56"
        ."\xFF\xD9"
        .'trailing bytes';
}

test('a JPEG keeps only what a decoder needs', function (): void {
    $result = Jpeg::normalize(sampleJpeg());

    expect($result['width'])->toBe(2)
        ->and($result['height'])->toBe(1)
        ->and($result['bytes'])->not->toContain('evil')
        ->and($result['bytes'])->not->toContain('script')
        ->and($result['bytes'])->not->toContain('trailing')
        ->and($result['bytes'])->toStartWith("\xFF\xD8")
        ->and($result['bytes'])->toEndWith("\xFF\xD9")
        ->and($result['bytes'])->toContain("\x12\xFF\x00\x34\xFF\xD0\x56");
});

test('damaged, arithmetic-coded and oversized JPEGs are refused', function (string $bytes): void {
    expect(static fn (): array => Jpeg::normalize($bytes, 100))->toThrow(InvalidImage::class);
})->with([
    'not a jpeg' => 'GIF89a',
    'truncated' => substr(sampleJpeg(), 0, 40),
    'arithmetic' => sampleJpeg(frame: "\xC9"),
    'too wide' => sampleJpeg(width: 101),
    'no frame' => "\xFF\xD8".jpegSegment(0xDA, "\x01\x01\x00\x00\x3F\x00")."\x00\xFF\xD9",
]);

test('preview images are sniffed by content, not by name', function (): void {
    $webp = (string) base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', true);

    expect(PreviewImage::sanitize($webp)->extension)->toBe('webp')
        ->and(PreviewImage::sanitize(sampleJpeg())->extension)->toBe('jpeg')
        ->and(static fn (): PreviewImage => PreviewImage::sanitize('<svg onload="alert(1)"/>'))->toThrow(InvalidImage::class)
        ->and(static fn (): PreviewImage => PreviewImage::sanitize(str_repeat('a', PreviewImage::MAX_BYTES + 1)))->toThrow(InvalidImage::class);
});
