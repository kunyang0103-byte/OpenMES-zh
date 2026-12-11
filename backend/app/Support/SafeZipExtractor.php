<?php

namespace App\Support;

use ZipArchive;

/**
 * Safe ZIP extractor enforcing streaming byte/entry quotas, Zip-Slip rejection,
 * and symbolic link / special file rejection.
 */
class SafeZipExtractor
{
    public const DEFAULT_MAX_FILES = 20000;

    public const DEFAULT_MAX_TOTAL_BYTES = 1073741824; // 1 GiB

    public const DEFAULT_MAX_FILE_BYTES = 536870912; // 512 MiB

    private const CHUNK_SIZE = 65536;

    /**
     * Extract a ZIP archive safely into $destDir.
     *
     * @param  array{
     *     max_files?: int,
     *     max_total_bytes?: int,
     *     max_file_bytes?: int,
     * }  $options
     * @return array{files: int, bytes: int}
     *
     * @throws \RuntimeException on invalid archive, Zip-Slip, symlink, or quota overflow.
     */
    public function extract(string $zipPath, string $destDir, array $options = []): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new \RuntimeException('ZipArchive PHP extension is required.');
        }

        $maxFiles = (int) ($options['max_files'] ?? self::DEFAULT_MAX_FILES);
        $maxTotalBytes = (int) ($options['max_total_bytes'] ?? self::DEFAULT_MAX_TOTAL_BYTES);
        $maxFileBytes = (int) ($options['max_file_bytes'] ?? self::DEFAULT_MAX_FILE_BYTES);

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Could not open ZIP file.');
        }

        $createdFiles = [];

        try {
            if ($zip->numFiles > $maxFiles) {
                throw new \RuntimeException("ZIP archive exceeds maximum entry limit ({$maxFiles}).");
            }

            if (is_link($destDir)) {
                throw new \RuntimeException('Extraction destination cannot be a symbolic link.');
            }

            if (! is_dir($destDir) && ! @mkdir($destDir, 0755, true) && ! is_dir($destDir)) {
                throw new \RuntimeException("Could not create extraction directory: {$destDir}");
            }

            $destReal = realpath($destDir);
            if ($destReal === false) {
                throw new \RuntimeException("Could not resolve extraction directory: {$destDir}");
            }

            $destPrefix = rtrim($destReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            $totalBytes = 0;
            $extractedFiles = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                if ($rawName === false) {
                    throw new \RuntimeException("Could not read ZIP entry name at index {$i}.");
                }

                $this->assertSafeEntryAttributes($zip, $i, $rawName);

                [$relativePath, $isDir] = $this->normalizeRelativePath($rawName);
                if ($relativePath === '') {
                    continue;
                }

                $targetPath = $destReal.DIRECTORY_SEPARATOR.$relativePath;
                $parentDir = $isDir ? $targetPath : dirname($targetPath);

                $this->ensureSafeDirectoryTree($destReal, $destPrefix, $parentDir);

                if ($isDir) {
                    continue;
                }

                $extractedFiles++;
                if ($extractedFiles > $maxFiles) {
                    throw new \RuntimeException("ZIP archive exceeds maximum file count ({$maxFiles}).");
                }

                if (is_link($targetPath)) {
                    throw new \RuntimeException("Target path is a symbolic link: {$rawName}");
                }

                $bytes = $this->streamEntryToFile($zip, $i, $rawName, $targetPath, $maxFileBytes, $totalBytes, $maxTotalBytes, $createdFiles);
                $totalBytes += $bytes;
            }

            return [
                'files' => $extractedFiles,
                'bytes' => $totalBytes,
            ];
        } catch (\Throwable $e) {
            foreach ($createdFiles as $createdFile) {
                if (is_file($createdFile)) {
                    @unlink($createdFile);
                }
            }
            throw $e;
        } finally {
            $zip->close();
        }
    }

    private function assertSafeEntryAttributes(ZipArchive $zip, int $index, string $rawName): void
    {
        $opsys = 0;
        $attr = 0;

        if (! $zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return;
        }

        $mode = ($attr >> 16) & 0170000;

        if ($mode === 0120000) {
            throw new \RuntimeException("ZIP archive contains a symbolic link entry: {$rawName}");
        }

        if ($opsys === ZipArchive::OPSYS_UNIX && $mode !== 0 && $mode !== 0100000 && $mode !== 0040000) {
            throw new \RuntimeException("ZIP archive contains a disallowed special file entry: {$rawName}");
        }
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function normalizeRelativePath(string $rawName): array
    {
        $normalized = str_replace('\\', '/', $rawName);

        if (
            $normalized === ''
            || str_contains($normalized, "\0")
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1
        ) {
            throw new \RuntimeException("ZIP archive contains an unsafe path: {$rawName}");
        }

        $isDir = str_ends_with($normalized, '/');
        $trimmed = trim($normalized, '/');
        if ($trimmed === '') {
            return ['', $isDir];
        }

        $cleanSegments = [];
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \RuntimeException("ZIP archive contains path traversal: {$rawName}");
            }
            $cleanSegments[] = $segment;
        }

        if ($cleanSegments === []) {
            return ['', $isDir];
        }

        return [implode(DIRECTORY_SEPARATOR, $cleanSegments), $isDir];
    }

    private function ensureSafeDirectoryTree(string $destReal, string $destPrefix, string $targetDir): void
    {
        if ($targetDir === $destReal) {
            return;
        }

        $relative = substr($targetDir, strlen($destPrefix));
        if ($relative === false || $relative === '') {
            return;
        }

        $current = $destReal;
        foreach (explode(DIRECTORY_SEPARATOR, $relative) as $segment) {
            if ($segment === '') {
                continue;
            }
            $current .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($current)) {
                throw new \RuntimeException("Extraction path encounters a symbolic link directory: {$current}");
            }

            if (is_file($current)) {
                throw new \RuntimeException("Extraction path collides with an existing file: {$current}");
            }

            if (! is_dir($current) && ! @mkdir($current, 0755) && ! is_dir($current)) {
                throw new \RuntimeException("Could not create extraction subdirectory: {$current}");
            }
        }

        $resolved = realpath($targetDir);
        if ($resolved === false || ($resolved !== $destReal && ! str_starts_with($resolved.DIRECTORY_SEPARATOR, $destPrefix))) {
            throw new \RuntimeException("Extracted directory escapes destination root: {$targetDir}");
        }
    }

    /**
     * @param  list<string>  $createdFiles
     */
    private function streamEntryToFile(
        ZipArchive $zip,
        int $index,
        string $rawName,
        string $targetPath,
        int $maxFileBytes,
        int $totalBytesSoFar,
        int $maxTotalBytes,
        array &$createdFiles,
    ): int {
        $stream = $zip->getStreamIndex($index);
        if ($stream === false) {
            throw new \RuntimeException("Could not open ZIP entry stream: {$rawName}");
        }

        $out = @fopen($targetPath, 'wb');
        if ($out === false) {
            fclose($stream);
            throw new \RuntimeException("Could not open extraction target file: {$rawName}");
        }

        $createdFiles[] = $targetPath;
        $entryBytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new \RuntimeException("Failed reading ZIP entry stream: {$rawName}");
                }

                $len = strlen($chunk);
                if ($len === 0) {
                    continue;
                }

                $entryBytes += $len;
                if ($entryBytes > $maxFileBytes) {
                    throw new \RuntimeException("ZIP entry exceeds maximum per-file size limit: {$rawName}");
                }

                if (($totalBytesSoFar + $entryBytes) > $maxTotalBytes) {
                    throw new \RuntimeException('ZIP archive exceeds maximum total extracted size limit.');
                }

                $written = fwrite($out, $chunk);
                if ($written === false || $written !== $len) {
                    throw new \RuntimeException("Failed writing extracted file: {$rawName}");
                }
            }
        } finally {
            fclose($stream);
            fclose($out);
        }

        return $entryBytes;
    }
}
