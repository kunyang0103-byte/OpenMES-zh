<?php

namespace App\Services\Execution\Testing;

use App\Services\Traceability\TestLog\TestLogParser;
use App\Services\Traceability\TestLog\TestRun;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use TypeError;

class DeviceTestReport
{
    public function __construct(private readonly TestLogParser $parser) {}

    /** Read one complete report. Files that fail decoding stay eligible for the pending archive. */
    public function decode(string $raw): array
    {
        try {
            $records = $this->records($raw);
            if (! $this->isSingleRun($records)) {
                return [null, null];
            }
            $hint = $records[0]['task_id'] ?? null;
            if ($hint !== null && (! is_string($hint) || ! Str::isUuid($hint))) {
                return [null, null];
            }
            return [$this->parser->parseRecords($records), $hint];
        } catch (JsonException|InvalidArgumentException|TypeError|\ErrorException) {
            return [null, null];
        }
    }

    private function records(string $raw): array
    {
        $raw = trim(str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw);
        $whole = json_decode($raw, true);
        if (is_array($whole)) {
            $records = $whole['records'] ?? (array_is_list($whole) ? $whole : [$whole]);

            return is_array($records) && array_is_list($records) ? $records : [];
        }

        return array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $raw), fn ($line) => trim($line) !== '')));
    }

    private function isSingleRun(array $records): bool
    {
        if ($records === [] || collect($records)->contains(fn ($row) => ! is_array($row) || array_is_list($row))) {
            return false;
        }
        $first = $records[0];
        $last = $records[array_key_last($records)];
        if (($first['evt'] ?? null) === 'run_start') {
            $events = array_column($records, 'evt');

            return ($last['evt'] ?? null) === 'run_end' && count(array_keys($events, 'run_start', true)) === 1
                && count(array_keys($events, 'run_end', true)) === 1;
        }
        if (($first['t'] ?? null) === 'cycle') {
            $events = array_column($records, 't');

            return ($last['t'] ?? null) === 'v' && count(array_keys($events, 'cycle', true)) === 1
                && count(array_keys($events, 'v', true)) === 1;
        }

        return count($records) === 1;
    }

    public static function hasRunKey(?TestRun $run): bool
    {
        return $run && $run->runIdDeclared && $run->runId !== null && trim($run->runId) !== ''
            && trim($run->runId) === $run->runId && mb_strlen($run->runId) <= 120;
    }
}
