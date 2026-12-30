<?php

namespace App\Services\CsvImport;

use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Csv\Exception as CsvException;
use League\Csv\Reader;
use SplFileObject;

class CsvParserService
{
    /** Detect the encoding across the whole file, including rows beyond the preview. */
    private function reader(string $filePath): Reader
    {
        $source = new SplFileObject($filePath, 'rb');
        $gb = false;
        $hasNull = false;
        foreach ($source as $line) {
            $hasNull = $hasNull || str_contains($line, "\0");
            if (! mb_check_encoding($line, 'UTF-8')) {
                $gb = true;
                break;
            }
        }

        if (! $gb && ! $hasNull) {
            $csv = Reader::createFromPath($filePath, 'r');
        } else {
            // Decode before CSV tokenization. php://temp spills larger files to
            // disk and closes automatically when the reader goes out of scope.
            $stream = fopen('php://temp', 'w+b');
            foreach ($source as $line) {
                $text = $gb ? @iconv('GB18030', 'UTF-8', $line) : $line;
                if ($text === false) {
                    throw new \InvalidArgumentException('文件编码无效，请另存为 UTF-8 或 GB18030 格式后重试。');
                }
                $text = str_replace("\0", '', $text);
                if (fwrite($stream, $text) !== strlen($text)) {
                    throw new \RuntimeException('无法暂存转换后的导入文件。');
                }
            }
            rewind($stream);
            $csv = Reader::createFromStream($stream);
        }

        return $csv->skipInputBOM()->setEscape('')->setHeaderOffset(0);
    }

    /**
     * Parse a CSV file and return headers + preview rows.
     *
     * @param  string  $filePath  Path to the uploaded CSV file
     * @param  int  $previewRows  Number of rows to preview (default: 5)
     *
     * @throws \Exception
     */
    public function parse(string $filePath, int $previewRows = 5): array
    {
        try {
            $csv = $this->reader($filePath);

            $headers = $csv->getHeader();
            $previewData = [];
            $totalRows = 0;

            // Stream records to avoid loading entire CSV files into memory.
            foreach ($csv->getRecords() as $row) {
                if ($totalRows < $previewRows) {
                    $previewData[] = array_values($row);
                }
                $totalRows++;
            }

            return [
                'headers' => $headers,
                'preview' => $previewData,
                'total_rows' => $totalRows,
            ];
        } catch (CsvException $e) {
            throw new \InvalidArgumentException('CSV 文件格式无效，请检查表头和数据。', previous: $e);
        }
    }

    /**
     * Sanitize an uploaded filename to prevent path traversal and special characters.
     */
    public function sanitizeFilename(string $originalName): string
    {
        $base = basename(str_replace('\\', '/', $originalName));
        $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?? '';
        $sanitized = ltrim(str_replace('..', '_', $sanitized), '.');

        return $sanitized !== '' ? substr($sanitized, 0, 120) : 'import.csv';
    }

    /**
     * Store uploaded CSV file temporarily.
     *
     * @param  UploadedFile  $file
     * @return string Temporary file path
     */
    public function storeTemporary($file): string
    {
        $safeName = $this->sanitizeFilename((string) $file->getClientOriginalName());
        $filename = 'csv_'.bin2hex(random_bytes(8)).'_'.$safeName;
        $path = $file->storeAs('csv-imports', $filename, 'local');
        if ($path === false) {
            throw new \RuntimeException('无法暂存上传的 CSV 文件。');
        }

        return Storage::disk('local')->path($path);
    }

    /**
     * Get full path from storage path.
     */
    public function getFullPath(string $storagePath): string
    {
        return Storage::disk('local')->path($storagePath);
    }

    /**
     * Validate CSV structure against required fields.
     *
     * @param  array  $headers  CSV headers
     * @param  array  $mapping  Column mapping configuration
     * @return array Validation errors (empty if valid)
     */
    public function validateMapping(array $headers, array $mapping, bool $hasTargetLine = false): array
    {
        $errors = [];

        // Check if all required fields are mapped. When an "assign all rows to
        // this line" override is set, the per-row line_code column is optional.
        $requiredFields = $hasTargetLine
            ? ['order_no', 'product_type_code', 'planned_qty']
            : ['order_no', 'line_code', 'product_type_code', 'planned_qty'];

        foreach ($requiredFields as $field) {
            if (! isset($mapping[$field]) || empty($mapping[$field]['csv_column'])) {
                $errors[] = "请为必填字段 {$field} 指定对应列。";
            } elseif (! in_array($mapping[$field]['csv_column'], $headers)) {
                $errors[] = "CSV 中不存在字段 {$field} 对应的列 {$mapping[$field]['csv_column']}。";
            }
        }

        return $errors;
    }

    /**
     * Stream and map CSV rows lazily without buffering raw rows in memory.
     *
     * @param  array  $mapping  Column mapping
     * @return Generator<int, array<string, mixed>>
     */
    public function streamWithMapping(string $filePath, array $mapping): Generator
    {
        $csv = $this->reader($filePath);

        foreach ($csv->getRecords() as $index => $row) {
            $mappedRow = [
                'row_number' => $index + 2, // +2 because: 0-indexed + header row
            ];

            foreach ($mapping as $field => $config) {
                if (isset($config['csv_column']) && isset($row[$config['csv_column']])) {
                    $mappedRow[$field] = $this->transformValue(
                        $row[$config['csv_column']],
                        $config['transform'] ?? null
                    );
                } else {
                    $mappedRow[$field] = $config['default'] ?? null;
                }
            }

            yield $mappedRow;
        }
    }

    /**
     * Read and parse CSV with mapping.
     *
     * @param  array  $mapping  Column mapping
     * @return array Parsed records
     */
    public function parseWithMapping(string $filePath, array $mapping): array
    {
        $mapped = [];

        foreach ($this->streamWithMapping($filePath, $mapping) as $mappedRow) {
            $mapped[] = $mappedRow;
        }

        return $mapped;
    }

    /**
     * Transform value based on configuration.
     */
    protected function transformValue($value, ?string $transform)
    {
        if (empty($transform)) {
            return trim($value);
        }

        switch ($transform) {
            case 'trim':
                return trim($value);
            case 'uppercase':
                return strtoupper(trim($value));
            case 'lowercase':
                return strtolower(trim($value));
            case 'integer':
            case 'float':
                $number = trim(mb_convert_kana((string) $value, 'as', 'UTF-8'));
                if ($number === '') {
                    return null;
                }
                if (! is_numeric($number) || ! is_finite((float) $number)) {
                    throw new \InvalidArgumentException('数字无效或超出范围，请检查导入文件。');
                }
                if ($transform === 'integer') {
                    if (! preg_match('/^[+-]?\d+$/D', $number) || $number < -2147483648 || $number > 2147483647) {
                        throw new \InvalidArgumentException('整数无效或超出范围，请检查导入文件。');
                    }

                    return (int) $number;
                }

                return (float) $number;
            case 'date':
                $value = trim(mb_convert_kana((string) $value, 'as', 'UTF-8'));
                if ($value === '') {
                    return null;
                }
                $value = preg_replace('/^(\d{4})年(\d{1,2})月(\d{1,2})日$/uD', '$1-$2-$3', $value);
                $date = date_parse($value);
                if ($date['error_count'] || $date['warning_count'] || ! $date['year'] || ! $date['month'] || ! $date['day']
                    || ! checkdate($date['month'], $date['day'], $date['year'])) {
                    throw new \InvalidArgumentException('日期无效，请检查导入文件。');
                }

                return sprintf('%04d-%02d-%02d', $date['year'], $date['month'], $date['day']);
            default:
                return trim($value);
        }
    }

    /**
     * Clean up temporary file.
     */
    public function cleanupTemporary(string $filePath): void
    {
        if (is_file($filePath)) {
            unlink($filePath);
        }
    }
}
