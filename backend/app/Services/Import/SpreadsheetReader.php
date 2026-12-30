<?php

namespace App\Services\Import;

use App\Services\Execution\Import\XlsxWorkbookReader;
use PhpOffice\PhpSpreadsheet\Calculation\Exception as CalculationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * The one file reader behind the unified importer: CSV (including GB18030
 * and legacy ERP encodings) and XLS/XLSX, normalised to the
 * same shape — a header list and associative rows keyed by header.
 *
 * Every row carries `_row`, its 1-based line (CSV) or sheet row (spreadsheet)
 * in the source file, so an error can point the user at the line they need to
 * open in Excel rather than at an index that skips blank lines.
 */
class SpreadsheetReader
{
    public const DELIMITERS = ['auto', 'comma', 'semicolon', 'tab'];

    public const ENCODINGS = ['utf-8', 'gb18030', 'iso-8859-1', 'windows-1250'];

    private const MAX_CELLS = 250_000;

    public const ROW_KEY = '_row';

    private const DELIMITER_CHARS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t"];

    /** Option value → the name iconv knows the code page by. */
    private const ICONV_ENCODINGS = ['gb18030' => 'GB18030', 'iso-8859-1' => 'ISO-8859-1', 'windows-1250' => 'CP1250'];

    /**
     * @param  array{delimiter?: string, encoding?: string}  $options
     * @param  int|null  $limit  stop after this many data rows (the preview);
     *                           `total` still counts every non-blank row
     * @return array{headers: list<string>, rows: list<array<string, mixed>>, total: int}
     */
    public function read(string $path, array $options = [], ?int $limit = null): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('导入文件不存在。');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $raw = in_array($ext, ['xlsx', 'xls'], true)
            ? $this->readSpreadsheet($path)
            : $this->readCsv($path, $options['delimiter'] ?? 'auto', $options['encoding'] ?? 'utf-8');

        return $this->normalise($raw, $limit);
    }

    /**
     * Raw cells: [[lineNumber, [cell, cell, …]], …] with the first entry the header line.
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private function readCsv(string $path, string $delimiter, string $encoding): array
    {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException('无法读取导入文件。');
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
            $encoding = 'utf-8';
        }

        // GB18030 includes GBK. Convert only complete, valid streams so malformed
        // bytes cannot silently disappear from an identifier.
        if (isset(self::ICONV_ENCODINGS[$encoding]) || ! mb_check_encoding($content, 'UTF-8')) {
            $converted = @iconv(self::ICONV_ENCODINGS[$encoding] ?? 'GB18030', 'UTF-8', $content);
            if ($converted === false) {
                throw new RuntimeException('无法识别文件编码，请另存为 UTF-8 格式后重试。');
            }
            $content = $converted;
        }

        $content = str_replace("\0", '', $content);
        $char = self::DELIMITER_CHARS[$delimiter] ?? $this->detectDelimiter($content);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $out = [];
        $line = 0;

        while (($cells = fgetcsv($handle, 0, $char, '"', '')) !== false) {
            $line++;

            if ($cells === [null]) {
                continue; // blank line
            }

            $out[] = [$line, array_map(fn ($c) => (string) ($c ?? ''), $cells)];
        }

        fclose($handle);

        return $out;
    }

    /** The most frequent candidate in the header line; comma when nothing matches. */
    private function detectDelimiter(string $content): string
    {
        $firstLine = strtok($content, "\r\n") ?: '';
        $best = ',';
        $bestCount = -1;

        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);

            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private function preflightWorkbook(string $path): string
    {
        // Never let the factory interpret a renamed XML/HTML file as another format.
        if (file_get_contents($path, false, null, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return IOFactory::READER_XLS;
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('文件不是有效的 Excel 工作簿。');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            XlsxWorkbookReader::validateArchive($zip);
            $budget = self::MAX_CELLS;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (! preg_match('/\.(?:xml|rels)$/iD', $zip->getNameIndex($i))) {
                    continue;
                }
                $size = $zip->statIndex($i)['size'];
                $content = $zip->getFromIndex($i, $size + 1);
                if ($content === false || strlen($content) !== $size || $content === '' || str_contains($content, "\0")
                    || stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
                    throw new RuntimeException('工作簿的 XML 中含有不允许的声明或编码，请重新导出。');
                }
                libxml_clear_errors();
                $xml = new XMLReader;
                if (! $xml->XML($content, null, LIBXML_NONET)) {
                    throw new RuntimeException('工作簿中的 XML 格式错误，请重新导出。');
                }
                while ($xml->read()) {
                    if ($xml->nodeType === XMLReader::DOC_TYPE) {
                        throw new RuntimeException('工作簿中不允许包含文档类型声明。');
                    }
                    if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'c' && --$budget < 0) {
                        throw new RuntimeException('工作簿的单元格数量超出限制，请拆分后重试。');
                    }
                }
                $xml->close();
                $error = libxml_get_last_error();
                if ($error !== false && $error->level >= LIBXML_ERR_ERROR) {
                    throw new RuntimeException('工作簿中的 XML 格式错误，请重新导出。');
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $zip->close();
        }

        return IOFactory::READER_XLSX;
    }

    /** @return list<array{0: int, 1: array<string, string>}> */
    private function readSpreadsheet(string $path): array
    {
        $reader = IOFactory::createReader($this->preflightWorkbook($path));
        $reader->setReadEmptyCells(false);
        $book = $reader->load($path);
        try {
            $sheet = $book->getActiveSheet();
            $headers = [];
            $rows = [];
            // WPS may style the entire sheet up to XFD. Never materialise blank
            // cells or rows. Scan row 1 headers independently of cell ordering so
            // non-row-major XLS sheets never drop data cells or scramble rows.
            foreach ($sheet->getCoordinates() as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                $row = $cell->getRow();
                $column = $cell->getColumn();
                $value = $this->cellText($cell);
                if ($value === '') {
                    continue;
                }
                if ($row === 1) {
                    $headers[$column] = $value;
                } else {
                    $rows[$row][$column] = $value;
                }
            }
            // Fill only vertical data merges on populated rows. A merged header
            // or a styled blank tail must never generate extra business records.
            $budget = self::MAX_CELLS;
            foreach ($sheet->getMergeCells() as $range) {
                [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($range);
                $column = Coordinate::stringFromColumnIndex($left);
                if ($left !== $right || $top < 2 || ! isset($headers[$column], $rows[$top][$column])) {
                    continue;
                }
                $budget -= $bottom - $top;
                if ($budget < 0 || $bottom < $top) {
                    throw new RuntimeException('工作表中的合并单元格范围无效或过大，请检查后重试。');
                }
                for ($row = $top + 1; $row <= $bottom; $row++) {
                    if (isset($rows[$row])) {
                        $rows[$row][$column] ??= $rows[$top][$column];
                    }
                }
            }
            $out = [1 => [1, $headers]];
            ksort($rows);
            foreach ($rows as $row => $cells) {
                $filtered = array_intersect_key($cells, $headers);
                if ($filtered !== []) {
                    $out[$row] = [$row, $filtered];
                }
            }

            return array_values($out);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function cellText(Cell $cell): string
    {
        try {
            $value = $cell->getCalculatedValue();
        } catch (CalculationException) {
            $cached = $cell->getOldCalculatedValue();
            $value = $cached === null || $cached === '' ? $cell->getValue() : $cached;
        }

        if ($value === null || $value === '') {
            return '';
        }

        // Supplying the resolved value prevents the date check from evaluating
        // the broken formula again. Leave rounding to each field's own scale.
        if (is_numeric($value) && is_finite((float) $value) && Date::isDateTime($cell, $value)) {
            $dt = Date::excelToDateTimeObject((float) $value);

            return (float) $value - floor((float) $value) > 0
                ? $dt->format('Y-m-d H:i:s')
                : $dt->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim(str_replace("\0", '', (string) $value));
    }

    /**
     * @param  list<array{0: int, 1: array<int|string, string>}>  $raw
     * @return array{headers: list<string>, rows: list<array<string, mixed>>, total: int}
     */
    private function normalise(array $raw, ?int $limit): array
    {
        if ($raw === []) {
            return ['headers' => [], 'rows' => [], 'total' => 0];
        }

        [, $headerCells] = array_shift($raw);

        // Blank headers are dropped (Excel pads trailing empty columns); duplicates
        // are suffixed so two "Name" columns do not silently collapse into one.
        $headerMap = [];
        $seen = [];

        foreach ($headerCells as $i => $cell) {
            $header = trim((string) $cell);

            if ($header === '' || $header === self::ROW_KEY) {
                continue;
            }

            if (isset($seen[$header])) {
                $seen[$header]++;
                $header .= ' ('.$seen[$header].')';
            } else {
                $seen[$header] = 1;
            }

            $headerMap[$i] = $header;
        }

        $rows = [];
        $total = 0;

        foreach ($raw as [$line, $cells]) {
            $assoc = [];

            foreach ($headerMap as $i => $header) {
                $assoc[$header] = trim((string) ($cells[$i] ?? ''));
            }

            if (array_filter($assoc, fn ($v) => $v !== '') === []) {
                continue; // trailing blank rows in Excel, empty lines in CSV
            }

            $total++;

            if ($limit !== null && count($rows) >= $limit) {
                continue;
            }

            $assoc[self::ROW_KEY] = $line;
            $rows[] = $assoc;
        }

        return ['headers' => array_values($headerMap), 'rows' => $rows, 'total' => $total];
    }
}
