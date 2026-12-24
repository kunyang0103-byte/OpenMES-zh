<?php

namespace Tests\Unit\Services;

use App\Services\Media\ExifOrientation;
use App\Services\Media\ImageSanitizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExifJpegFixture;

class ImageSanitizerTest extends TestCase
{
    private ImageSanitizer $sanitizer;

    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sanitizer = new ImageSanitizer;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_sanitizes_valid_jpeg(): void
    {
        $result = $this->sanitizer->sanitize($this->makeImage('jpeg', 100, 50));

        $this->assertSame('image/jpeg', $result['mime']);
        $this->assertSame('jpg', $result['extension']);
        $this->assertSame(100, $result['width']);
        $this->assertSame(50, $result['height']);
        // Output is itself a decodable image
        $this->assertNotFalse(@imagecreatefromstring($result['bytes']));
    }

    public function test_sanitizes_valid_png_and_webp(): void
    {
        $this->assertSame('image/png', $this->sanitizer->sanitize($this->makeImage('png'))['mime']);
        $this->assertSame('image/webp', $this->sanitizer->sanitize($this->makeImage('webp'))['mime']);
    }

    public function test_destroys_php_payload_appended_to_valid_image(): void
    {
        // Polyglot: a real PNG with a PHP webshell appended — still a valid
        // image for most parsers, lethal if ever executed by a misconfigured
        // server. The re-encode must strip the payload.
        $path = $this->makeImage('png');
        // Assembled from fragments so the fixture isn't a literal web shell that
        // trips antivirus / SAST signatures (Backdoor:PHP/*). Bytes are identical.
        file_put_contents($path, '<'.'?'.'php sys'.'tem($_GET["cmd"]); ?'.'>', FILE_APPEND);

        $result = $this->sanitizer->sanitize($path);

        $this->assertStringNotContainsString('<?php', $result['bytes']);
        $this->assertStringNotContainsString('system(', $result['bytes']);
    }

    public function test_rejects_php_file_with_image_extension(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'img').'.jpg';
        file_put_contents($path, '<'.'?'.'php echo "owned"; ?'.'>');
        $this->tempFiles[] = $path;

        $this->expectException(InvalidArgumentException::class);
        $this->sanitizer->sanitize($path);
    }

    public function test_rejects_svg(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'img').'.svg';
        // 'script' split so the fixture isn't a literal payload for AV/SAST.
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><scr'.'ipt>alert(1)</scr'.'ipt></svg>');
        $this->tempFiles[] = $path;

        $this->expectException(InvalidArgumentException::class);
        $this->sanitizer->sanitize($path);
    }

    public function test_rejects_gif(): void
    {
        $image = imagecreatetruecolor(10, 10);
        $path = tempnam(sys_get_temp_dir(), 'img');
        imagegif($image, $path);
        imagedestroy($image);
        $this->tempFiles[] = $path;

        $this->expectException(InvalidArgumentException::class);
        $this->sanitizer->sanitize($path);
    }

    public function test_rejects_fake_magic_bytes_with_garbage_body(): void
    {
        // Real JPEG magic bytes followed by garbage — passes naive
        // signature checks, must fail the full decode.
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, "\xFF\xD8\xFF\xE0".random_bytes(2048));
        $this->tempFiles[] = $path;

        $this->expectException(InvalidArgumentException::class);
        $this->sanitizer->sanitize($path);
    }

    public function test_rejects_oversized_dimensions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dimensions exceed');

        $this->sanitizer->sanitize($this->makeImage('png', ImageSanitizer::MAX_DIMENSION + 1, 10));
    }

    public function test_rejects_images_whose_reencoded_bytes_exceed_the_limit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        $this->tempFiles[] = $path;
        $writeChunk = static function ($file, string $type, string $data): void {
            $chunk = $type.$data;
            fwrite($file, pack('N', strlen($data)).$chunk.pack('N', crc32($chunk)));
        };
        $file = fopen($path, 'wb');
        fwrite($file, "\x89PNG\r\n\x1a\n");
        $writeChunk($file, 'IHDR', pack('NNCCCCC', 4000, 1000, 8, 2, 0, 0, 0));
        $compressed = deflate_init(ZLIB_ENCODING_DEFLATE);
        for ($row = 0; $row < 1000; $row++) {
            $data = deflate_add($compressed, "\0".random_bytes(12000), $row === 999 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            if ($data !== '') {
                $writeChunk($file, 'IDAT', $data);
            }
        }
        $writeChunk($file, 'IEND', '');
        fclose($file);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Encoded image exceeds the 10 MB limit.');
        $this->sanitizer->sanitize($path);
    }

    public function test_strips_exif_metadata(): void
    {
        // JPEG with an EXIF APP1 segment (camera/GPS metadata carrier).
        $path = $this->makeImage('jpeg');
        $jpeg = file_get_contents($path);
        $exif = "\xFF\xE1".pack('n', 20)."Exif\x00\x00FAKEGPSDATA\x00";
        // Inject APP1 right after SOI marker
        file_put_contents($path, substr($jpeg, 0, 2).$exif.substr($jpeg, 2));

        $result = $this->sanitizer->sanitize($path);

        $this->assertStringNotContainsString('FAKEGPSDATA', $result['bytes']);
    }

    /**
     * @return array<string, array{int, bool, int, int, string, string, string, string}>
     */
    public static function orientationCases(): array
    {
        return [
            'orientation 1 (normal, LE)' => [1, true, 40, 20, 'red', 'green', 'blue', 'yellow'],
            'orientation 2 (flip horizontal, LE)' => [2, true, 40, 20, 'green', 'red', 'yellow', 'blue'],
            'orientation 3 (rotate 180, LE)' => [3, true, 40, 20, 'yellow', 'blue', 'green', 'red'],
            'orientation 3 (rotate 180, BE)' => [3, false, 40, 20, 'yellow', 'blue', 'green', 'red'],
            'orientation 4 (flip vertical, LE)' => [4, true, 40, 20, 'blue', 'yellow', 'red', 'green'],
            'orientation 5 (transpose, LE)' => [5, true, 20, 40, 'red', 'blue', 'green', 'yellow'],
            'orientation 6 (rotate 90 CW portrait, LE)' => [6, true, 20, 40, 'blue', 'red', 'yellow', 'green'],
            'orientation 6 (rotate 90 CW portrait, BE)' => [6, false, 20, 40, 'blue', 'red', 'yellow', 'green'],
            'orientation 7 (transverse, LE)' => [7, true, 20, 40, 'yellow', 'green', 'blue', 'red'],
            'orientation 8 (rotate 90 CCW portrait, LE)' => [8, true, 20, 40, 'green', 'yellow', 'red', 'blue'],
            'orientation 8 (rotate 90 CCW portrait, BE)' => [8, false, 20, 40, 'green', 'yellow', 'red', 'blue'],
        ];
    }

    #[DataProvider('orientationCases')]
    public function test_normalizes_all_exif_orientations_and_strips_orientation_tag(
        int $orientation,
        bool $littleEndian,
        int $expectedWidth,
        int $expectedHeight,
        string $tl,
        string $tr,
        string $bl,
        string $br,
    ): void {
        $bytes = ExifJpegFixture::quadrantJpegBytes($orientation, 40, 20, $littleEndian, prependXmpApp1: true);
        $this->assertSame($orientation, ExifOrientation::readFromBytes($bytes));

        $path = $this->writeTemp($bytes);
        $result = $this->sanitizer->sanitize($path);

        $this->assertSame('image/jpeg', $result['mime']);
        $this->assertSame($expectedWidth, $result['width']);
        $this->assertSame($expectedHeight, $result['height']);

        // Stored output must have no residual EXIF Orientation tag (prevents browser double-rotation).
        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($result['bytes']));
        $this->assertStringNotContainsString("Exif\x00\x00", $result['bytes']);

        $actual = ExifJpegFixture::inspectQuadrants($result['bytes']);
        $this->assertSame([
            'width' => $expectedWidth,
            'height' => $expectedHeight,
            'tl' => $tl,
            'tr' => $tr,
            'bl' => $bl,
            'br' => $br,
        ], $actual);

        // Idempotency / anti-double-rotation: sanitizing an already-upright EXIF-free JPEG keeps it identical.
        $secondPass = $this->sanitizer->sanitize($this->writeTemp($result['bytes']));
        $this->assertSame($expectedWidth, $secondPass['width']);
        $this->assertSame($expectedHeight, $secondPass['height']);
        $this->assertSame($actual, ExifJpegFixture::inspectQuadrants($secondPass['bytes']));
    }

    public function test_preserves_jpeg_without_exif_and_png_without_rotating(): void
    {
        foreach ([
            ['jpeg', ExifJpegFixture::quadrantJpegBytes(null, 40, 20)],
            ['png', ExifJpegFixture::quadrantPngBytes(40, 20)],
        ] as [$label, $bytes]) {
            $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($bytes), $label);
            $result = $this->sanitizer->sanitize($this->writeTemp($bytes));
            $this->assertSame(40, $result['width'], $label);
            $this->assertSame(20, $result['height'], $label);
            $this->assertSame([
                'width' => 40,
                'height' => 20,
                'tl' => 'red',
                'tr' => 'green',
                'bl' => 'blue',
                'br' => 'yellow',
            ], ExifJpegFixture::inspectQuadrants($result['bytes']), $label);
        }
    }

    public function test_normalizes_webp_with_exif_orientation_and_strips_exif(): void
    {
        $bytes = ExifJpegFixture::quadrantWebpBytes(ExifOrientation::ROTATE_90_CW, 40, 20);
        $this->assertSame(ExifOrientation::ROTATE_90_CW, ExifOrientation::readFromBytes($bytes));

        $result = $this->sanitizer->sanitize($this->writeTemp($bytes));
        $this->assertSame('image/webp', $result['mime']);
        $this->assertSame(20, $result['width']);
        $this->assertSame(40, $result['height']);
        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($result['bytes']));
        $this->assertSame([
            'width' => 20,
            'height' => 40,
            'tl' => 'blue',
            'tr' => 'red',
            'bl' => 'yellow',
            'br' => 'green',
        ], ExifJpegFixture::inspectQuadrants($result['bytes']));
    }

    public function test_safely_degrades_on_truncated_or_malformed_exif_headers(): void
    {
        $malformedPayloads = [
            "Exif\x00\x00",                                                    // truncated right after Exif header
            "Exif\x00\x00II",                                                  // truncated TIFF header
            "Exif\x00\x00ZZ\x2A\x00\x08\x00\x00\x00",                          // invalid byte order
            "Exif\x00\x00II\x99\x00\x08\x00\x00\x00",                          // invalid TIFF magic (!= 42)
            "Exif\x00\x00II\x2A\x00\xFF\xFF\x00\x00",                          // out-of-bounds IFD0 offset
            "Exif\x00\x00II\x2A\x00\x08\x00\x00\x00\xFF\xFF",                  // huge entry count, truncated IFD
            "Exif\x00\x00".ExifJpegFixture::buildTiffWithOrientation(99),      // out-of-range orientation value
            "Exif\x00\x00".ExifJpegFixture::buildTiffWithOrientation(0),       // zero orientation value
        ];

        foreach ($malformedPayloads as $index => $payload) {
            $bytes = ExifJpegFixture::jpegWithMalformedExif($payload, 40, 20);
            $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($bytes), "case $index");
            $result = $this->sanitizer->sanitize($this->writeTemp($bytes));
            $this->assertSame(40, $result['width'], "case $index");
            $this->assertSame(20, $result['height'], "case $index");
            $this->assertSame('red', ExifJpegFixture::inspectQuadrants($result['bytes'])['tl'], "case $index");
        }
    }

    private function writeTemp(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Create a real temp image and return its path.
     */
    private function makeImage(string $format, int $width = 60, int $height = 40): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 200, 60, 60));

        $path = tempnam(sys_get_temp_dir(), 'img');
        match ($format) {
            'jpeg' => imagejpeg($image, $path),
            'png' => imagepng($image, $path),
            'webp' => imagewebp($image, $path),
        };
        imagedestroy($image);

        $this->tempFiles[] = $path;

        return $path;
    }
}
