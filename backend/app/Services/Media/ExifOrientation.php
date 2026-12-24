<?php

namespace App\Services\Media;

use GdImage;

/**
 * Pure-PHP EXIF Orientation parser and GD pixel normalizer.
 *
 * Production PHP-FPM images may omit ext-exif and imagick. Parsing the JPEG
 * APP1 (Exif\0\0) and WebP EXIF TIFF IFD0 tag 0x0112 directly guarantees
 * deterministic orientation detection in every PHP runtime without external
 * extensions, and safely degrades to NORMAL (1) on malformed or truncated data.
 */
final class ExifOrientation
{
    public const NORMAL = 1;

    public const FLIP_HORIZONTAL = 2;

    public const ROTATE_180 = 3;

    public const FLIP_VERTICAL = 4;

    public const TRANSPOSE = 5;

    public const ROTATE_90_CW = 6;

    public const TRANSVERSE = 7;

    public const ROTATE_90_CCW = 8;

    private const MAX_HEADER_READ_BYTES = 2 * 1024 * 1024;

    private const MAX_IFD_ENTRIES = 512;

    private const TAG_ORIENTATION = 0x0112;

    private const TIFF_TYPE_SHORT = 3;

    private const TIFF_TYPE_LONG = 4;

    public static function readFromFile(string $path): int
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return self::NORMAL;
        }

        $bytes = @file_get_contents($path, false, null, 0, self::MAX_HEADER_READ_BYTES);
        if (! is_string($bytes) || $bytes === '') {
            return self::NORMAL;
        }

        return self::readFromBytes($bytes);
    }

    public static function readFromBytes(string $bytes): int
    {
        $length = strlen($bytes);
        if ($length < 4) {
            return self::NORMAL;
        }

        if ($bytes[0] === "\xFF" && $bytes[1] === "\xD8") {
            return self::readJpegOrientation($bytes);
        }

        if ($length >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return self::readWebpOrientation($bytes);
        }

        return self::NORMAL;
    }

    /**
     * Rotate and/or flip a GD image into upright orientation (EXIF Orientation = 1).
     *
     * Note that PHP GD's imagerotate() rotates COUNTER-CLOCKWISE for positive angles:
     *  - Orientation 6 (rotate 90° clockwise)        => imagerotate($image, -90, 0)
     *  - Orientation 8 (rotate 90° counter-clockwise) => imagerotate($image, 90, 0)
     *  - Orientation 3 (rotate 180°)                  => imagerotate($image, 180, 0)
     *  - Orientation 2 (mirror horizontal)            => imageflip(IMG_FLIP_HORIZONTAL)
     *  - Orientation 4 (mirror vertical)              => imageflip(IMG_FLIP_VERTICAL)
     *  - Orientation 5 (transpose)                    => imagerotate(-90) then flip horizontal
     *  - Orientation 7 (transverse)                   => imagerotate(+90) then flip horizontal
     *
     * Never throws; degrades safely to the original GdImage if GD rotation fails.
     */
    public static function applyToGd(GdImage $image, int $orientation): GdImage
    {
        return match ($orientation) {
            self::FLIP_HORIZONTAL => self::flip($image, IMG_FLIP_HORIZONTAL),
            self::ROTATE_180 => self::rotate($image, 180),
            self::FLIP_VERTICAL => self::flip($image, IMG_FLIP_VERTICAL),
            self::TRANSPOSE => self::rotateAndFlipHorizontal($image, -90),
            self::ROTATE_90_CW => self::rotate($image, -90),
            self::TRANSVERSE => self::rotateAndFlipHorizontal($image, 90),
            self::ROTATE_90_CCW => self::rotate($image, 90),
            default => $image,
        };
    }

    private static function readJpegOrientation(string $bytes): int
    {
        $length = strlen($bytes);
        $offset = 2; // Skip SOI (0xFFD8)

        while ($offset + 1 < $length) {
            if ($bytes[$offset] !== "\xFF") {
                return self::NORMAL;
            }

            while ($offset < $length && $bytes[$offset] === "\xFF") {
                $offset++;
            }

            if ($offset >= $length) {
                return self::NORMAL;
            }

            $marker = ord($bytes[$offset]);
            $offset++;

            // EOI (0xD9) or Start of Scan (0xDA): metadata segments end here.
            if ($marker === 0xD9 || $marker === 0xDA) {
                return self::NORMAL;
            }

            // Standalone markers without a length payload.
            if ($marker === 0x00 || $marker === 0x01 || $marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }

            if ($offset + 2 > $length) {
                return self::NORMAL;
            }

            $segmentLength = unpack('n', substr($bytes, $offset, 2))[1];
            if ($segmentLength < 2 || $offset + $segmentLength > $length) {
                return self::NORMAL;
            }

            $payloadOffset = $offset + 2;
            $payloadLength = $segmentLength - 2;

            if ($marker === 0xE1 && $payloadLength >= 14 && substr($bytes, $payloadOffset, 6) === "Exif\x00\x00") {
                $orientation = self::parseTiffOrientation(substr($bytes, $payloadOffset + 6, $payloadLength - 6));
                if ($orientation !== null) {
                    return $orientation;
                }
            }

            $offset += $segmentLength;
        }

        return self::NORMAL;
    }

    private static function readWebpOrientation(string $bytes): int
    {
        $length = strlen($bytes);
        $offset = 12; // Skip RIFF + file size + WEBP

        while ($offset + 8 <= $length) {
            $chunkId = substr($bytes, $offset, 4);
            $chunkSize = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $payloadOffset = $offset + 8;

            if ($chunkSize < 0 || $payloadOffset + $chunkSize > $length) {
                return self::NORMAL;
            }

            if ($chunkId === 'EXIF' && $chunkSize >= 8) {
                $payload = substr($bytes, $payloadOffset, $chunkSize);
                if (str_starts_with($payload, "Exif\x00\x00")) {
                    $payload = substr($payload, 6);
                }
                $orientation = self::parseTiffOrientation($payload);
                if ($orientation !== null) {
                    return $orientation;
                }
            }

            $offset = $payloadOffset + $chunkSize + ($chunkSize & 1);
        }

        return self::NORMAL;
    }

    private static function parseTiffOrientation(string $tiff): ?int
    {
        $tiffLength = strlen($tiff);
        if ($tiffLength < 8) {
            return null;
        }

        $byteOrder = substr($tiff, 0, 2);
        if ($byteOrder === 'II') {
            $u16 = 'v';
            $u32 = 'V';
        } elseif ($byteOrder === 'MM') {
            $u16 = 'n';
            $u32 = 'N';
        } else {
            return null;
        }

        $magic = unpack($u16, substr($tiff, 2, 2))[1];
        if ($magic !== 42) {
            return null;
        }

        $ifdOffset = unpack($u32, substr($tiff, 4, 4))[1];
        if ($ifdOffset < 8 || $ifdOffset + 2 > $tiffLength) {
            return null;
        }

        $entryCount = min(unpack($u16, substr($tiff, $ifdOffset, 2))[1], self::MAX_IFD_ENTRIES);

        for ($i = 0; $i < $entryCount; $i++) {
            $entryOffset = $ifdOffset + 2 + ($i * 12);
            if ($entryOffset + 12 > $tiffLength) {
                return null;
            }

            $tag = unpack($u16, substr($tiff, $entryOffset, 2))[1];
            if ($tag !== self::TAG_ORIENTATION) {
                continue;
            }

            $type = unpack($u16, substr($tiff, $entryOffset + 2, 2))[1];
            $count = unpack($u32, substr($tiff, $entryOffset + 4, 4))[1];
            if ($count < 1) {
                return null;
            }

            if ($type === self::TIFF_TYPE_SHORT) {
                $value = unpack($u16, substr($tiff, $entryOffset + 8, 2))[1];
            } elseif ($type === self::TIFF_TYPE_LONG) {
                $value = unpack($u32, substr($tiff, $entryOffset + 8, 4))[1];
            } else {
                return null;
            }

            return ($value >= self::NORMAL && $value <= self::ROTATE_90_CCW) ? $value : null;
        }

        return null;
    }

    private static function flip(GdImage $image, int $mode): GdImage
    {
        if (function_exists('imageflip')) {
            @imageflip($image, $mode);
        }

        return $image;
    }

    private static function rotate(GdImage $image, float $angle): GdImage
    {
        if (! function_exists('imagerotate')) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private static function rotateAndFlipHorizontal(GdImage $image, float $angle): GdImage
    {
        if (! function_exists('imagerotate')) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);
        if (! $rotated instanceof GdImage) {
            return $image;
        }

        return self::flip($rotated, IMG_FLIP_HORIZONTAL);
    }
}
