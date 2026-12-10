<?php

namespace App\Services\Execution\Import;

use InvalidArgumentException;
use SimpleXMLElement;
use ZipArchive;

class XlsxWorkbookReader
{
    public const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;

    private const MAX_ENTRY_BYTES = 20 * 1024 * 1024;

    private const MAX_TOTAL_BYTES = 50 * 1024 * 1024;

    private const MAX_EXPANDED_CELLS = 250_000;

    private const PACKAGE_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const DOCUMENT_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const STRICT_DOCUMENT_NS = 'http://purl.oclc.org/ooxml/officeDocument/relationships';

    /**
     * Sheet indexes are zero-based. Rows use Excel's one-based row number and
     * sparse, zero-based columns. Numeric values retain their exact XML text.
     */
    public function read(string $path, int|string|null $sheet = null, bool $skipHiddenSheets = true, bool $trimTrailingEmpty = true): array
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > self::MAX_UPLOAD_BYTES) {
            throw new InvalidArgumentException('The workbook must be a readable file no larger than 15 MB.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('The file is not a valid XLSX archive.');
        }

        try {
            $this->validateArchive($zip);
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relationships = $this->relationships($this->xml($zip, 'xl/_rels/workbook.xml.rels', self::PACKAGE_NS));
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->si as $entry) {
                    $strings[] = $this->richText($entry);
                }
            }

            $sheets = [];
            $index = 0;
            $budget = self::MAX_EXPANDED_CELLS;
            foreach ($workbook->sheets->sheet ?? [] as $entry) {
                $attributes = $entry->attributes();
                $name = (string) $attributes['name'];
                $hidden = in_array((string) $attributes['state'], ['hidden', 'veryHidden'], true);
                $position = $index++;
                if (($skipHiddenSheets && $hidden) || ($sheet !== null && $sheet !== $position && $sheet !== $name)) {
                    continue;
                }
                $id = (string) ($entry->attributes(self::DOCUMENT_NS)['id']
                    ?? $entry->attributes(self::STRICT_DOCUMENT_NS)['id'] ?? '');
                if (! isset($relationships[$id])) {
                    // A workbook may also include chart sheets.
                    continue;
                }
                $rows = $this->rows($this->xml($zip, $relationships[$id]), $strings, $trimTrailingEmpty, $budget);
                $sheets[] = ['index' => $position, 'name' => $name, 'hidden' => $hidden, 'rows' => $rows];
            }
            if ($sheet !== null && $sheets === []) {
                throw new InvalidArgumentException('The selected worksheet could not be found.');
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    private function validateArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles > 500) {
            throw new InvalidArgumentException('The workbook contains too many archive entries.');
        }
        $total = 0;
        $seen = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false || isset($seen[$entry['name']])) {
                throw new InvalidArgumentException('The workbook contains invalid archive entries.');
            }
            $seen[$entry['name']] = true;
            $total += $entry['size'];
            if (($entry['size'] > self::MAX_ENTRY_BYTES && preg_match('/\.(?:xml|rels)$/iD', $entry['name']))
                || $total > self::MAX_TOTAL_BYTES
                || ($entry['comp_size'] > 0 && $entry['size'] > 200 * $entry['comp_size'])) {
                throw new InvalidArgumentException('The workbook exceeds the archive expansion limits.');
            }
        }
    }

    private function xml(ZipArchive $zip, string $name, ?string $namespace = null): SimpleXMLElement
    {
        $content = $zip->getFromName($name, self::MAX_ENTRY_BYTES + 1);
        if ($content === false || strlen($content) > self::MAX_ENTRY_BYTES) {
            throw new InvalidArgumentException('The workbook is missing a required XML part or it exceeds the size limit.');
        }
        if (str_contains($content, "\0") || stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('Workbook XML contains a forbidden declaration or encoding.');
        }
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false) {
            throw new InvalidArgumentException('The workbook contains malformed XML.');
        }

        $namespaces = array_intersect($xml->getDocNamespaces(), [
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            'http://purl.oclc.org/ooxml/spreadsheetml/main',
        ]);
        $namespace ??= reset($namespaces) ?: null;

        return $namespace ? $xml->children($namespace) : $xml;
    }

    private function relationships(SimpleXMLElement $xml): array
    {
        $paths = [];
        foreach ($xml->Relationship as $rel) {
            $rel = $rel->attributes();
            if (! str_ends_with((string) $rel['Type'], '/worksheet') || strcasecmp((string) $rel['TargetMode'], 'External') === 0) {
                continue;
            }
            $target = rawurldecode((string) $rel['Target']);
            $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
            if (! preg_match('~^xl/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.xml$~iD', $path)) {
                throw new InvalidArgumentException('The workbook contains an invalid worksheet reference.');
            }
            $paths[(string) $rel['Id']] = $path;
        }

        return $paths;
    }

    private function rows(SimpleXMLElement $xml, array $strings, bool $trimTrailingEmpty, int &$budget): array
    {
        $rows = [];
        $number = 0;
        $last = 0;
        foreach ($xml->sheetData->row ?? [] as $row) {
            $attributes = $row->attributes();
            $number = isset($attributes['r']) ? (int) $attributes['r'] : $number + 1;
            $rows[$number] ??= [];
            $column = -1;
            foreach ($row->c as $cell) {
                $attributes = $cell->attributes();
                $column = isset($attributes['r']) ? $this->coordinate((string) $attributes['r'])[0] : $column + 1;
                $value = $this->value($cell, $strings);
                if ($value !== null && $value !== '') {
                    $rows[$number][$column] = $value;
                    $last = max($last, $number);
                }
                if (--$budget < 0) {
                    throw new InvalidArgumentException('The worksheet contains too many cells.');
                }
            }
            if (--$budget < 0 || $number < 1 || $number > 1_048_576) {
                throw new InvalidArgumentException('The worksheet contains too many rows or cells.');
            }
        }
        foreach ($xml->mergeCells->mergeCell ?? [] as $merge) {
            $parts = explode(':', (string) $merge->attributes()['ref']);
            [$startColumn, $startRow] = $this->coordinate($parts[0]);
            [$endColumn, $endRow] = $this->coordinate($parts[1] ?? $parts[0]);
            $value = $rows[$startRow][$startColumn] ?? null;
            if ($value === null) {
                continue;
            }
            $budget -= ($endColumn - $startColumn + 1) * ($endRow - $startRow + 1);
            if ($budget < 0 || $endColumn < $startColumn || $endRow < $startRow) {
                throw new InvalidArgumentException('The worksheet contains an invalid or oversized merged range.');
            }
            $last = max($last, $endRow);
            for ($row = $startRow; $row <= $endRow; $row++) {
                for ($column = $startColumn; $column <= $endColumn; $column++) {
                    $rows[$row][$column] ??= $value;
                }
            }
        }
        if ($trimTrailingEmpty) {
            $rows = array_filter($rows, fn (int $row) => $row <= $last, ARRAY_FILTER_USE_KEY);
        }
        ksort($rows);
        foreach ($rows as &$row) {
            ksort($row);
        }

        return $rows;
    }

    private function coordinate(string $reference): array
    {
        if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $reference, $parts)) {
            throw new InvalidArgumentException('The worksheet contains an invalid cell reference.');
        }
        $column = 0;
        foreach (str_split($parts[1]) as $letter) {
            $column = 26 * $column + ord($letter) - 64;
        }
        $row = (int) $parts[2];
        if ($column > 16_384 || $row > 1_048_576) {
            throw new InvalidArgumentException('The worksheet contains an out-of-bounds cell reference.');
        }

        return [$column - 1, $row];
    }

    private function value(SimpleXMLElement $cell, array $strings): string|bool|null
    {
        $value = isset($cell->v) ? (string) $cell->v : null;

        return match ((string) $cell->attributes()['t']) {
            's' => $value !== null && ctype_digit($value) && isset($strings[(int) $value]) ? $strings[(int) $value]
                : throw new InvalidArgumentException('The workbook contains an invalid shared string reference.'),
            'inlineStr' => $this->richText($cell->is),
            'b' => $value === null ? null : $value === '1',
            'e' => null,
            default => $value,
        };
    }

    private function richText(SimpleXMLElement $entry): string
    {
        $text = (string) $entry->t;
        foreach ($entry->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }
}
