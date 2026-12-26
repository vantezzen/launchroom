<?php

declare(strict_types=1);

namespace App\Support\Images;

/**
 * A site preview picture (D166, docs/09 R63): a capture or a page's
 * og:image, rebuilt by {@see Webp}, {@see Png} or {@see Jpeg} so only
 * bytes we wrote are stored and served, with a fixed content type.
 */
final readonly class PreviewImage
{
    /** og:images larger than this are not downloaded. */
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /** 1440×900 at 2x is 2880 wide; og:images are usually 1200×630. */
    public const int MAX_SIDE = 2880;

    public const array CONTENT_TYPES = [
        'webp' => 'image/webp',
        'png' => 'image/png',
        'jpeg' => 'image/jpeg',
    ];

    /**
     * @param  'webp'|'png'|'jpeg'  $extension
     */
    public function __construct(
        public string $bytes,
        public string $extension,
        public int $width,
        public int $height,
    ) {}

    /**
     * @throws InvalidImage
     */
    public static function sanitize(string $bytes): self
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw InvalidImage::because('The image is too large.');
        }

        if (str_starts_with($bytes, 'RIFF')) {
            $image = Webp::normalize($bytes, self::MAX_SIDE);
            $extension = 'webp';
        } elseif (str_starts_with($bytes, Png::SIGNATURE)) {
            $image = Png::normalize($bytes, self::MAX_SIDE);
            $extension = 'png';
        } elseif (str_starts_with($bytes, "\xFF\xD8")) {
            $image = Jpeg::normalize($bytes, self::MAX_SIDE);
            $extension = 'jpeg';
        } else {
            throw InvalidImage::because('Only WebP, PNG and JPEG pictures are used.');
        }

        return new self($image['bytes'], $extension, $image['width'], $image['height']);
    }

    public function contentType(): string
    {
        return self::CONTENT_TYPES[$this->extension];
    }

    /** Short content hash: the file name and the URL's cache buster. */
    public function version(): string
    {
        return substr(hash('sha256', $this->bytes), 0, 16);
    }
}
