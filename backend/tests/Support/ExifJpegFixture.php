<?php

namespace Tests\Support;

use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Generates real binary JPEG/PNG/WebP fixtures with four distinct color
 * quadrants and spec-compliant binary EXIF APP1 headers for orientation tests.
 *
 * Raw sensor layout (before orientation transform):
 *  - Top-Left:     RED    (240,  20,  20)
 *  - Top-Right:    GREEN  ( 20, 220,  20)
 *  - Bottom-Left:  BLUE   ( 20,  20, 240)
 *  - Bottom-Right: YELLOW (240, 220,  20)
 */
final class ExifJpegFixture
{
    public static function quadrantJpegBytes(
        ?int $orientation = null,
        int $width = 40,
        int $height = 20,
        bool $littleEndian = true,
        bool $prependXmpApp1 = false,
    ): string {
        $base = self::encodeQuadrantImage('jpeg', $width, $height);

        $prefix = '';
        if ($prependXmpApp1) {
            $xmpPayload = "http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta/>";
            $prefix .= "\xFF\xE1".pack('n', strlen($xmpPayload) + 2).$xmpPayload;
        }

        if ($orientation !== null) {
            $prefix .= self::buildExifApp1Segment($orientation, $littleEndian);
        }

        return $prefix === '' ? $base : substr($base, 0, 2).$prefix.substr($base, 2);
    }

    public static function quadrantPngBytes(int $width = 40, int $height = 20): string
    {
        return self::encodeQuadrantImage('png', $width, $height);
    }

    public static function quadrantWebpBytes(?int $orientation = null, int $width = 40, int $height = 20, bool $littleEndian = true): string
    {
        $base = self::encodeQuadrantImage('webp', $width, $height);
        if ($orientation === null) {
            return $base;
        }

        // Append a valid RIFF EXIF chunk and update the RIFF container length.
        $tiff = self::buildTiffWithOrientation($orientation, $littleEndian);
        $chunk = 'EXIF'.pack('V', strlen($tiff)).$tiff.(strlen($tiff) % 2 === 1 ? "\x00" : '');
        $combined = $base.$chunk;
        $riffSize = strlen($combined) - 8;

        return 'RIFF'.pack('V', $riffSize).substr($combined, 8);
    }

    public static function jpegWithMalformedExif(string $rawApp1Payload, int $width = 40, int $height = 20): string
    {
        $base = self::encodeQuadrantImage('jpeg', $width, $height);
        $segment = "\xFF\xE1".pack('n', strlen($rawApp1Payload) + 2).$rawApp1Payload;

        return substr($base, 0, 2).$segment.substr($base, 2);
    }

    public static function uploadedFile(string $bytes, string $name, string $mime): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes)->mimeType($mime);
    }

    public static function buildExifApp1Segment(int $orientation, bool $littleEndian = true): string
    {
        $payload = "Exif\x00\x00".self::buildTiffWithOrientation($orientation, $littleEndian);

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }

    public static function buildTiffWithOrientation(int $orientation, bool $littleEndian = true): string
    {
        $u16 = $littleEndian ? 'v' : 'n';
        $u32 = $littleEndian ? 'V' : 'N';
        $byteOrder = $littleEndian ? 'II' : 'MM';

        // TIFF header (8 bytes): byte order, magic 42, IFD0 offset = 8
        $header = $byteOrder.pack($u16, 42).pack($u32, 8);
        // IFD0: 2 entries (Make dummy + Orientation 0x0112) + next IFD offset 0
        $entryCount = pack($u16, 2);
        // Entry 1: tag 0x0100 (ImageWidth), LONG, count 1, value 40
        $entry1 = pack($u16, 0x0100).pack($u16, 4).pack($u32, 1).pack($u32, 40);
        // Entry 2: tag 0x0112 (Orientation), SHORT (3), count 1, left-justified 2-byte value + 2-byte pad
        $entry2 = pack($u16, 0x0112).pack($u16, 3).pack($u32, 1).pack($u16, $orientation)."\x00\x00";
        $nextIfd = pack($u32, 0);

        return $header.$entryCount.$entry1.$entry2.$nextIfd;
    }

    /**
     * Inspect an encoded image's decoded dimensions and four corner quadrant colors.
     *
     * @return array{width: int, height: int, tl: string, tr: string, bl: string, br: string}
     */
    public static function inspectQuadrants(string $bytes): array
    {
        $image = @imagecreatefromstring($bytes);
        assert($image instanceof GdImage, 'Encoded bytes must decode via GD');

        $width = imagesx($image);
        $height = imagesy($image);

        // Sample safely inside each quadrant away from borders and 8x8 JPEG block boundaries.
        $dx = max(1, (int) floor($width / 4));
        $dy = max(1, (int) floor($height / 4));

        return [
            'width' => $width,
            'height' => $height,
            'tl' => self::classifyPixel($image, $dx, $dy),
            'tr' => self::classifyPixel($image, $width - 1 - $dx, $dy),
            'bl' => self::classifyPixel($image, $dx, $height - 1 - $dy),
            'br' => self::classifyPixel($image, $width - 1 - $dx, $height - 1 - $dy),
        ];
    }

    private static function encodeQuadrantImage(string $format, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $midX = intdiv($width, 2);
        $midY = intdiv($height, 2);

        $red = (int) imagecolorallocate($image, 240, 20, 20);
        $green = (int) imagecolorallocate($image, 20, 220, 20);
        $blue = (int) imagecolorallocate($image, 20, 20, 240);
        $yellow = (int) imagecolorallocate($image, 240, 220, 20);

        imagefilledrectangle($image, 0, 0, $midX - 1, $midY - 1, $red);
        imagefilledrectangle($image, $midX, 0, $width - 1, $midY - 1, $green);
        imagefilledrectangle($image, 0, $midY, $midX - 1, $height - 1, $blue);
        imagefilledrectangle($image, $midX, $midY, $width - 1, $height - 1, $yellow);

        $stream = fopen('php://temp', 'w+b');
        match ($format) {
            'jpeg' => imagejpeg($image, $stream, 98),
            'png' => imagepng($image, $stream, 6),
            'webp' => imagewebp($image, $stream, 98),
        };
        rewind($stream);
        $bytes = (string) stream_get_contents($stream);
        fclose($stream);

        return $bytes;
    }

    private static function classifyPixel(GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;

        if ($r > 150 && $g > 150 && $b < 100) {
            return 'yellow';
        }
        if ($r > 150 && $g < 100 && $b < 100) {
            return 'red';
        }
        if ($g > 140 && $r < 100 && $b < 100) {
            return 'green';
        }
        if ($b > 150 && $r < 100 && $g < 100) {
            return 'blue';
        }

        return sprintf('rgb(%d,%d,%d)', $r, $g, $b);
    }
}
