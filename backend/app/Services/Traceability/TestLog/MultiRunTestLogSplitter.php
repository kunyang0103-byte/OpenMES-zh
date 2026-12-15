<?php

namespace App\Services\Traceability\TestLog;

use Illuminate\Validation\ValidationException;
use JsonException;

final class MultiRunTestLogSplitter
{
    /** @return list<array{line: int, records: list<array>, raw: string}> */
    public function split(string $jsonl): array
    {
        $runs = [];
        $index = -1;
        $format = null;
        $native = new NativeTestRunFormat;
        $cycle = new CompactCycleFormat;
        $events = new EventStreamFormat;
        $offset = 0;
        $line = 0;
        $previousEnd = 0;
        while ($offset < strlen($jsonl)) {
            $line++;
            $lineStart = $offset;
            $end = strpos($jsonl, "\n", $offset);
            $raw = substr($jsonl, $offset, ($end === false ? strlen($jsonl) : $end) - $offset);
            $offset += strlen($raw) + 1;
            if ($end !== false && str_ends_with($raw, "\r")) {
                $raw = substr($raw, 0, -1);
            }
            $text = trim($line === 1 && str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw, " \t\r");
            if ($text === '') {
                continue;
            }
            try {
                $record = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw ValidationException::withMessages(['jsonl' => "第 {$line} 行的 JSON 格式错误。"]);
            }
            if (! is_array($record) || ! $record || $text[0] !== '{') {
                throw ValidationException::withMessages(['jsonl' => "第 {$line} 行须为非空 JSON 对象。"]);
            }

            $start = match (true) {
                $cycle->supports($record) => 't',
                $events->supports($record) => 'evt',
                $native->supports($record) => 'native',
                default => null,
            };
            if ($start !== null) {
                if (count($runs) >= 200) {
                    throw ValidationException::withMessages(['jsonl' => "第 {$line} 行超出单次导入的 200 轮上限。"]);
                }
                $format = $start;
                $index++;
                $runs[] = ['line' => $line, 'records' => [], 'raw' => $raw];
            } elseif ($format === null || $format === 'native' || ! isset($record[$format])) {
                throw ValidationException::withMessages(['jsonl' => "第 {$line} 行无法匹配测试轮次，请检查起始记录。"]);
            } else {
                $runs[$index]['raw'] .= substr($jsonl, $previousEnd, $lineStart - $previousEnd).$raw;
            }
            $previousEnd = $lineStart + strlen($raw);
            $runs[$index]['records'][] = $record;
        }

        return $runs;
    }
}
