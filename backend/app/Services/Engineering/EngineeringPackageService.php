<?php

namespace App\Services\Engineering;

use App\Models\EngineeringDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Validates and extracts interactive-HTML packages (#179 Phase 3). A zip is
 * treated as ACTIVE content: it is strictly validated (zip-slip, entry count,
 * extracted size, inner-extension allowlist) and unpacked into an isolated
 * per-document directory on the private disk. The viewer then serves those files
 * behind a signed, CSP-locked route — never inserted into the app DOM.
 */
class EngineeringPackageService
{
    public function disk(): string
    {
        return config('engineering.disk', 'local');
    }

    /**
     * Extracted files for a document live under this isolated per-document prefix.
     * The id is a sequential key, not a secret — access is authorised by the
     * signed viewer URL, never by the path being unguessable.
     */
    public function extractDir(EngineeringDocument $doc): string
    {
        return "engineering/interactive/{$doc->id}";
    }

    /**
     * Validate a zip package and extract it to the document's isolated directory.
     *
     * @return array{extracted_size:int, file_count:int, entry_point:?string}
     *
     * @throws ValidationException on any archive-safety violation.
     */
    public function extract(EngineeringDocument $doc, string $absZipPath, ?string $declaredEntry = null): array
    {
        $entry = $declaredEntry === null ? null : $this->normalizePath($declaredEntry);
        if ($entry !== null && ! in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), ['html', 'htm'], true)) {
            $this->fail('交互包入口必须是 HTML 文件。');
        }

        $zip = new ZipArchive;
        if ($zip->open($absZipPath) !== true) {
            $this->fail('交互包不是有效的压缩文件。');
        }

        $maxFiles = (int) config('engineering.max_files', 2000);
        $maxBytes = (int) config('engineering.max_extracted_bytes', 500 * 1024 * 1024);
        $maxFileBytes = (int) config('engineering.max_extracted_file_bytes', 64 * 1024 * 1024);
        $allowed = array_flip((array) config('engineering.inner_extensions', []));

        if ($zip->numFiles > $maxFiles) {
            $zip->close();
            $this->fail('交互包内的文件数量超过限制。');
        }

        $disk = Storage::disk($this->disk());
        $prefix = $this->extractDir($doc);
        $total = 0;
        $count = 0;
        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            $normalized = $this->normalizePath((string) $name);
            if ($name === false || str_contains($normalized, "\0") || str_starts_with($normalized, '/')
                || preg_match('/^[A-Za-z]:/', $normalized) || in_array('..', explode('/', $normalized), true)) {
                $zip->close();
                $this->fail('交互包中存在不安全的路径。');
            }
            if (str_ends_with($normalized, '/') || $normalized === '') {
                continue;
            }

            $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
            if ($ext === '' || ! isset($allowed[$ext])) {
                $zip->close();
                $this->fail('交互包内存在不允许的文件类型。');
            }

            // Stream the entry out, counting the REAL decompressed bytes (never the
            // archive's declared size, which an attacker controls) and aborting the
            // moment a per-file or cumulative cap is exceeded. A php://temp buffer
            // spills to disk past 2 MB, so a zip-bomb entry can't inflate into
            // memory — it is stopped after at most $maxFileBytes.
            $stream = $zip->getStreamIndex($i);
            if ($stream === false) {
                $zip->close();
                $this->fail('无法读取交互包。');
            }

            $buffer = fopen('php://temp/maxmemory:'.(2 * 1024 * 1024), 'r+');
            if ($buffer === false) {
                fclose($stream);
                $zip->close();
                $this->fail('无法读取交互包。');
            }
            $fileBytes = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    // A read error must fail the whole extraction, never write a
                    // truncated asset and count it as successfully extracted.
                    fclose($stream);
                    fclose($buffer);
                    $zip->close();
                    $this->fail('无法读取交互包。');
                }
                $len = strlen($chunk);
                $fileBytes += $len;
                $total += $len;
                if ($fileBytes > $maxFileBytes || $total > $maxBytes) {
                    fclose($stream);
                    fclose($buffer);
                    $zip->close();
                    $this->fail('交互包解压后超过大小限制。');
                }
                fwrite($buffer, $chunk);
            }
            fclose($stream);

            rewind($buffer);
            $written = $disk->writeStream("{$prefix}/{$normalized}", $buffer);
            fclose($buffer);
            if ($written === false) {
                $zip->close();
                $this->fail('无法保存交互包。');
            }

            $names[] = $normalized;
            $count++;
        }

        $zip->close();

        if ($count === 0) {
            $this->fail('交互包为空。');
        }

        if ($entry !== null && ! in_array($entry, $names, true)) {
            $this->fail('交互包中找不到指定的入口文件。');
        }
        if ($entry === null) {
            $html = array_values(array_filter(
                $names,
                fn (string $n) => in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), ['html', 'htm'], true),
            ));
            if ($html === []) {
                $this->fail('交互包中没有 HTML 入口文件。');
            }
            $entry = in_array('index.html', $html, true) ? 'index.html' : $html[0];
        }

        return ['extracted_size' => $total, 'file_count' => $count, 'entry_point' => $entry];
    }

    /** Remove the extracted directory (called when the document is force-deleted). */
    public function deleteExtracted(EngineeringDocument $doc): void
    {
        Storage::disk($this->disk())->deleteDirectory($this->extractDir($doc));
    }

    private function normalizePath(string $name): string
    {
        // Strip only complete leading ./ segments, preserving hidden names and traversal markers.
        return (string) preg_replace('#^(?:\./)+#', '', str_replace('\\', '/', $name));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
