<?php

declare(strict_types=1);

namespace App\Support\Images;

/**
 * JPEG without metadata (site preview og:images, D166): the marker segments
 * are parsed one by one and written again with only what a decoder needs
 * (quantisation and Huffman tables, the frame header, restart interval and
 * the scans with their entropy-coded data). APPn (EXIF, XMP, ICC, Adobe),
 * comments, unknown markers and trailing bytes are dropped; the frame must
 * be baseline or progressive Huffman with 1 or 3 components and within
 * the size limit.
 */
final class Jpeg
{
    /** DQT, DHT, DRI. */
    private const array TABLES = [0xDB, 0xC4, 0xDD];

    /** SOF0 baseline, SOF1 extended, SOF2 progressive (Huffman only). */
    private const array FRAMES = [0xC0, 0xC1, 0xC2];

    /** Lossless, hierarchical and arithmetic-coded frames, arithmetic tables. */
    private const array UNSUPPORTED = [0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCC, 0xCD, 0xCE, 0xCF];

    private const int MAX_SEGMENTS = 512;

    /**
     * @return array{bytes: string, width: int, height: int}
     *
     * @throws InvalidImage
     */
    public static function normalize(string $bytes, int $maxSide = 2400): array
    {
        $length = strlen($bytes);

        if ($length < 4 || ! str_starts_with($bytes, "\xFF\xD8")) {
            throw InvalidImage::because('This is not a JPEG image.');
        }

        $out = "\xFF\xD8";
        $offset = 2;
        $size = null;
        $scans = 0;

        for ($segments = 0; ; $segments++) {
            if ($segments >= self::MAX_SEGMENTS || $offset + 2 > $length || $bytes[$offset] !== "\xFF") {
                throw InvalidImage::because('The JPEG image is damaged.');
            }

            // Fill bytes before a marker are allowed.
            while ($offset + 1 < $length && $bytes[$offset + 1] === "\xFF") {
                $offset++;
            }

            $marker = ord($bytes[$offset + 1] ?? "\x00");
            $offset += 2;

            if ($marker === 0xD9) {
                break;
            }

            if ($offset + 2 > $length) {
                throw InvalidImage::because('The JPEG image is damaged.');
            }

            $segmentLength = (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);

            if ($segmentLength < 2 || $offset + $segmentLength > $length) {
                throw InvalidImage::because('The JPEG image is damaged.');
            }

            $segment = substr($bytes, $offset, $segmentLength);
            $offset += $segmentLength;

            if (in_array($marker, self::FRAMES, true)) {
                if ($size !== null) {
                    throw InvalidImage::because('The JPEG image is damaged.');
                }

                $size = self::frame($segment, $maxSide);
            } elseif ($marker === 0xDA) {
                if ($size === null) {
                    throw InvalidImage::because('The JPEG image is damaged.');
                }

                $end = self::scanEnd($bytes, $offset);
                $out .= "\xFF\xDA".$segment.substr($bytes, $offset, $end - $offset);
                $offset = $end;
                $scans++;

                continue;
            } elseif (in_array($marker, self::UNSUPPORTED, true)) {
                throw InvalidImage::because('This kind of JPEG is not supported.');
            } elseif (! in_array($marker, self::TABLES, true)) {
                // APPn, COM and anything else: dropped.
                continue;
            }

            $out .= "\xFF".chr($marker).$segment;
        }

        if ($size === null || $scans === 0) {
            throw InvalidImage::because('The JPEG image is damaged.');
        }

        return ['bytes' => $out."\xFF\xD9", 'width' => $size[0], 'height' => $size[1]];
    }

    /**
     * @return array{int, int}
     */
    private static function frame(string $segment, int $maxSide): array
    {
        if (strlen($segment) < 8) {
            throw InvalidImage::because('The JPEG image is damaged.');
        }

        $precision = ord($segment[2]);
        $height = (ord($segment[3]) << 8) | ord($segment[4]);
        $width = (ord($segment[5]) << 8) | ord($segment[6]);
        $components = ord($segment[7]);

        if ($precision !== 8 || ! in_array($components, [1, 3], true) || strlen($segment) !== 8 + 3 * $components) {
            throw InvalidImage::because('This kind of JPEG is not supported.');
        }

        if ($width < 1 || $height < 1 || $width > $maxSide || $height > $maxSide) {
            throw InvalidImage::because("The image must be at most {$maxSide}×{$maxSide} pixels.");
        }

        return [$width, $height];
    }

    /**
     * Where a scan's entropy-coded data ends: the next marker that is not
     * a stuffed zero or a restart marker.
     */
    private static function scanEnd(string $bytes, int $offset): int
    {
        $length = strlen($bytes);

        while (($position = strpos($bytes, "\xFF", $offset)) !== false) {
            if ($position + 1 >= $length) {
                break;
            }

            $next = ord($bytes[$position + 1]);

            if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                $offset = $position + 2;

                continue;
            }

            return $position;
        }

        throw InvalidImage::because('The JPEG image is damaged.');
    }
}
