<?php

namespace App\Services\CsvImport;

use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Csv\Exception as CsvException;
use League\Csv\Reader;

class CsvParserService
{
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
            $csv = Reader::createFromPath($filePath, 'r');
            $csv->skipInputBOM()->setHeaderOffset(0); // First row contains headers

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
            throw new \Exception('Invalid CSV file: '.$e->getMessage());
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
                $errors[] = "Required field '{$field}' is not mapped";
            } elseif (! in_array($mapping[$field]['csv_column'], $headers)) {
                $errors[] = "Mapped column '{$mapping[$field]['csv_column']}' for field '{$field}' does not exist in CSV";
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
        $csv = Reader::createFromPath($filePath, 'r');
        $csv->skipInputBOM()->setHeaderOffset(0);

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
                return (int) $value;
            case 'float':
                return (float) $value;
            case 'date':
                $value = trim((string) $value);
                if ($value === '') {
                    return null;
                }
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
        if (file_exists($filePath)) {
            unlink($filePath);
        }
    }
}
