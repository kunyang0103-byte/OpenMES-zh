<?php

namespace App\Services\Erp;

use App\Http\Requests\Api\V1\Erp\ImportMaterialDispatchesRequest;
use App\Services\Execution\Execution;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

class ErpDispatchBridgeService
{
    private const IMPORT_PATH = '/api/v1/erp/material-dispatches/import';

    public static function allowedUrl(string $url, bool $read = true): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        $allowed = ['127.0.0.1', 'localhost', '[::1]'];
        if ($read) {
            $allowed = [...$allowed, ...config('execution.erp_read_allowed_http_hosts', [])];
        }

        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($host, $allowed, true));
    }

    public static function readableFile(string $path): bool
    {
        return $path !== '' && ! str_contains($path, '://') && ! str_contains($path, "\0")
            && is_file($path) && is_readable($path);
    }

    public function readFile(string $path): string
    {
        Execution::require(self::readableFile($path), '快照文件不可读。');
        $raw = @file_get_contents($path);
        Execution::require($raw !== false, '快照文件不可读。');

        return $raw;
    }

    public function readUrl(string $url): string
    {
        Execution::require(self::allowedUrl($url), '请配置获准的 ERP 只读地址，或指定本地导出文件。');
        try {
            $request = Http::withoutRedirecting()->acceptJson()->connectTimeout(8)->timeout(30);
            if (filled($token = config('execution.erp_read_token'))) {
                $request->withToken($token);
            }
            $response = $request->get($url);
        } catch (Throwable) {
            throw ValidationException::withMessages(['source' => 'ERP 只读接口连接失败或超时，原生效数据已保留。']);
        }
        Execution::require($response->successful(), 'ERP 只读请求失败（HTTP '.$response->status().'），原生效数据已保留。');

        return $response->body();
    }

    /** Dedicated feeds and offline exports accept the ERP snapshot, import envelope or a bare row list. */
    public function dispatchPayload(string $raw, bool $unified = false): array
    {
        $raw = ltrim(str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw);
        Execution::require($raw !== '', '发料快照为空。');
        try {
            if ($raw[0] === '{' || $raw[0] === '[') {
                $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if ($unified && $raw[0] === '{' && ! array_key_exists('material_dispatches', $data) && ! array_key_exists('dispatches', $data)) {
                    return ['material_dispatches' => [], 'snapshot_at' => $data['snapshot_at'] ?? null, 'missing_dispatches' => true];
                }
                $rows = $raw[0] === '[' ? $data : ($data['material_dispatches'] ?? $data['dispatches'] ?? null);
            } else {
                $rows = $this->csvRows($raw);
            }
        } catch (JsonException) {
            throw ValidationException::withMessages(['source' => '发料快照 JSON 格式无效。']);
        }
        Execution::require(is_array($rows) && array_is_list($rows), '发料快照须包含发料记录列表。');

        return ['material_dispatches' => $rows, 'snapshot_at' => $data['snapshot_at'] ?? null];
    }

    private function csvRows(string $raw): array
    {
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $raw);
            rewind($stream);
            $headers = array_map('trim', fgetcsv($stream, escape: '') ?: []);
            Execution::require(in_array('external_reference', $headers, true) && ! in_array('', $headers, true)
                && count(array_unique($headers)) === count($headers), '发料 CSV 表头无效。');
            $rows = [];
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                Execution::require(count($headers) === count($values), '发料 CSV 列数与表头不符。');
                $row = array_filter(array_combine($headers, array_map('trim', $values)), fn ($value) => $value !== '');
                if (isset($row['serials'])) {
                    $row['serials'] = str_starts_with($row['serials'], '[')
                        ? json_decode($row['serials'], true, 512, JSON_THROW_ON_ERROR)
                        : preg_split('/\s*[,，;|]\s*/u', $row['serials']);
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /** A null result distinguishes an unconfigured source from an empty export. */
    public function voucherRows(?array &$warnings = null): ?array
    {
        $warnings = [];
        $url = trim((string) config('execution.erp_read_feeds.material_dispatch'));
        $file = trim((string) config('execution.erp_dispatch_read_file'));
        $snapshot = trim((string) config('execution.erp_snapshot_url'));
        if ($url === '' && $file === '' && $snapshot === '') {
            return null;
        }
        $raw = $url !== '' || $file === '' ? $this->readUrl($url ?: $snapshot) : $this->readFile($file);
        $payload = $this->dispatchPayload($raw, unified: $url === '' && $file === '');
        if (! empty($payload['missing_dispatches'])) {
            $warnings[] = '统一快照未提供发料记录，请核对 ERP 只读数据源。';

            return [];
        }
        $rows = $payload['material_dispatches'];
        $request = new ImportMaterialDispatchesRequest;
        $rules = $request->rules();
        foreach (['erp_job_no', 'work_order_no'] as $field) {
            $rules['dispatches.*.'.$field] = 'nullable|string|max:100';
        }
        $fields = [];
        foreach (array_keys($rules) as $key) {
            if (str_starts_with($key, 'dispatches.*.')) {
                $fields[] = explode('.', $key)[2];
            }
        }
        $result = [];
        $invalid = [];
        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                $invalid[] = $index + 1;

                continue;
            }
            $row = array_map(fn ($value) => is_string($value) ? trim($value) : $value, Arr::only($row, $fields));
            $row = array_filter($row, fn ($value) => $value !== '' && $value !== null);
            if (Validator::make(['dispatches' => [$row]], $rules, $request->messages())->fails()) {
                $invalid[] = $index + 1;

                continue;
            }
            $key = $row['external_reference'];
            $row['quantity'] = (string) BigDecimal::of((string) $row['quantity'])->stripTrailingZeros();
            ksort($row);
            Execution::require(! isset($result[$key]) || $result[$key] === $row, "ERP 发料凭据 {$key} 存在多条不一致的记录，请核对只读源。");
            $result[$key] = $row;
        }

        if ($invalid !== []) {
            $sample = array_slice($invalid, 0, 20);
            $warnings[] = '已过滤 '.count($invalid).' 条无效发料记录，请核对源文件行号 '.implode('、', $sample).'。';
            Log::warning('ERP 发料只读源存在无效行', ['count' => count($invalid), 'rows' => $sample]);
        }

        return array_values($result);
    }

    public function batches(?string $file): iterable
    {
        $url = trim((string) config('execution.erp_read_feeds.material_dispatch'));
        if ($file === null && $url === '' && filled(config('execution.erp_dispatch_read_file'))) {
            $file = config('execution.erp_dispatch_read_file');
        }
        $raw = $file !== null ? $this->readFile($file) : $this->readUrl($url ?: trim((string) config('execution.erp_snapshot_url')));
        $rows = $this->dispatchPayload($raw, unified: $url === '' && $file === null)['material_dispatches'];
        $request = new ImportMaterialDispatchesRequest;
        $rules = $request->rules();
        // Keep unrelated export columns out of the OpenMES request.
        $fields = [];
        foreach (array_keys($rules) as $key) {
            if (str_starts_with($key, 'dispatches.*.')) {
                $fields[] = explode('.', $key)[2];
            }
        }
        foreach (array_chunk($rows, 200) as $batch) {
            $data = Validator::make(['dispatches' => $batch], $rules, $request->messages())->validate();
            yield array_map(fn ($row) => Arr::only($row, $fields), $data['dispatches']);
        }
    }

    /** The destination and credentials belong to OpenMES and are independent of the read-only source. */
    public function push(array $batch): array
    {
        $base = rtrim(trim((string) config('execution.erp_dispatch_push_url')), '/');
        $key = config('execution.erp_dispatch_push_api_key');
        $token = config('execution.erp_dispatch_push_token');
        Execution::require(self::allowedUrl($base, read: false) && parse_url($base, PHP_URL_QUERY) === null
            && in_array(parse_url($base, PHP_URL_PATH), [null, self::IMPORT_PATH], true), '请配置有效的 OpenMES 推送地址。');
        Execution::require(filled($key) !== filled($token), '请配置一种 OpenMES 推送凭据。');
        $url = str_ends_with($base, self::IMPORT_PATH) ? $base : $base.self::IMPORT_PATH;
        try {
            $request = Http::withoutRedirecting()->acceptJson()->connectTimeout(8)->timeout(60);
            $request = filled($key) ? $request->withHeaders(['X-Api-Key' => $key]) : $request->withToken($token);
            $response = $request->post($url, ['dispatches' => $batch]);
        } catch (Throwable) {
            throw ValidationException::withMessages(['target' => 'OpenMES 发料导入请求失败或超时，请核对导入记录。']);
        }
        Execution::require($response->successful(), 'OpenMES 发料导入失败（HTTP '.$response->status().'）。');
        $report = $response->json('data');
        Execution::require(is_int($report['imported'] ?? null) && is_int($report['skipped'] ?? null)
            && is_array($report['errors'] ?? null) && count($batch) === $report['imported'] + $report['skipped'] + count($report['errors']),
            'OpenMES 发料导入响应无效。');

        return $report;
    }
}
