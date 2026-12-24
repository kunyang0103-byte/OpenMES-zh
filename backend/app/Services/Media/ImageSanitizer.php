<?php

namespace App\Services\Media;

use InvalidArgumentException;
use Throwable;

/**
 * Security gate for user-uploaded images.
 *
 * Every accepted image is fully DECODED and RE-ENCODED from raw pixels via GD.
 * This is the core defense: the stored file contains only pixel data produced
 * by this server, so anything smuggled inside the original is destroyed —
 * PHP/script payloads appended to a valid image (polyglot files), malicious
 * EXIF/ICC chunks, and embedded metadata (incl. GPS) never reach the disk.
 *
 * Only raster formats are accepted. SVG is rejected by design (XML — can
 * carry scripts), as is GIF (low value for work instructions, extra parser
 * surface). The output format always matches the validated input format.
 */
class ImageSanitizer
{
    /** Formats we re-encode. Keys are the GD image types. */
    private const SUPPORTED = [
        IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'extension' => 'jpg'],
        IMAGETYPE_PNG => ['mime' => 'image/png', 'extension' => 'png'],
        IMAGETYPE_WEBP => ['mime' => 'image/webp', 'extension' => 'webp'],
    ];

    public const MAX_DIMENSION = 6000;

    public const MAX_PIXELS = 20_000_000;

    public const MAX_ENCODED_BYTES = 10 * 1024 * 1024;

    /**
     * Decode + re-encode an uploaded image file.
     *
     * @param  string  $sourcePath  absolute path of the uploaded temp file
     * @return array{bytes: string, mime: string, extension: string, width: int, height: int}
     *
     * @throws InvalidArgumentException when the file is not a clean raster image
     */
    public function sanitize(string $sourcePath): array
    {
        // Type detection from CONTENT (magic bytes), never from name/headers.
        $info = $sourcePath === '' ? false : @getimagesize($sourcePath);
        if ($info === false || ! isset(self::SUPPORTED[$info[2]])) {
            throw new InvalidArgumentException('File is not a supported image (JPEG, PNG, WebP).');
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException('Image has invalid dimensions.');
        }
        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new InvalidArgumentException(
                'Image dimensions exceed the '.self::MAX_DIMENSION.'px limit.'
            );
        }
        if ($width * $height > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Image exceeds the 20 megapixel limit.');
        }

        $format = self::SUPPORTED[$info[2]];

        $encoded = $this->encode($sourcePath, $info[2]);

        return [
            'bytes' => $encoded['bytes'],
            'mime' => $format['mime'],
            'extension' => $format['extension'],
            'width' => $encoded['width'],
            'height' => $encoded['height'],
        ];
    }

    /**
     * @return array{bytes: string, width: int, height: int}
     */
    private function encode(string $sourcePath, int $type): array
    {
        $output = null;
        $image = null;
        try {
            $original = @file_get_contents($sourcePath);
            if (! is_string($original)) {
                throw new InvalidArgumentException('Image could not be decoded.');
            }
            $orientation = in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
                ? ExifOrientation::readFromBytes($original)
                : ExifOrientation::NORMAL;
            $image = @imagecreatefromstring($original);
            if ($image === false) {
                throw new InvalidArgumentException('Image could not be decoded.');
            }
            unset($original);
            if ($orientation !== ExifOrientation::NORMAL) {
                $image = ExifOrientation::applyToGd($image, $orientation);
            }
            $width = imagesx($image);
            $height = imagesy($image);
            imagesavealpha($image, true);
            $output = fopen('php://temp', 'w+b');
            if (! is_resource($output)) {
                throw new InvalidArgumentException('Image could not be re-encoded.');
            }
            $encoded = match ($type) {
                IMAGETYPE_JPEG => @imagejpeg($image, $output, 90),
                IMAGETYPE_PNG => @imagepng($image, $output, 6),
                IMAGETYPE_WEBP => @imagewebp($image, $output, 90),
            };
            if (! $encoded || ! rewind($output)) {
                throw new InvalidArgumentException('Image could not be re-encoded.');
            }
            $bytes = stream_get_contents($output, self::MAX_ENCODED_BYTES + 1);
            if ($bytes === false || $bytes === '') {
                throw new InvalidArgumentException('Image could not be re-encoded.');
            }
            if (strlen($bytes) > self::MAX_ENCODED_BYTES) {
                throw new InvalidArgumentException('Encoded image exceeds the 10 MB limit.');
            }

            return [
                'bytes' => $bytes,
                'width' => $width,
                'height' => $height,
            ];
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Image could not be decoded or re-encoded.', previous: $exception);
        } finally {
            $image = null;
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }
}
