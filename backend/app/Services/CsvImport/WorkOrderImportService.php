<?php

namespace App\Services\CsvImport;

use App\Models\ApiKey;
use App\Models\Line;
use App\Models\ProductType;
use App\Models\WorkOrder;
use App\Rules\WholePieces;
use App\Services\Erp\Concerns\ReportsImportRows;
use App\Services\Erp\ErpWorkOrderControlService;
use App\Services\ProcessTemplate\SnapshotService;
use App\Support\CurrencyRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WorkOrderImportService
{
    use ReportsImportRows;

    public function __construct(
        protected CsvParserService $csvParser,
        protected SnapshotService $snapshotService,
        protected ErpWorkOrderControlService $control,
    ) {}

    /**
     * Import work orders from parsed CSV data.
     *
     * @param  array  $mappedData  Parsed and mapped CSV data
     * @param  string  $strategy  Import strategy (update_or_create, skip_existing, error_on_duplicate)
     * @return array Import results
     */
    public function import(array $mappedData, string $strategy, ?int $targetLineId = null): array
    {
        $successful = 0;
        $updated = 0;
        $failed = 0;
        $skipped = 0;
        $errorLog = [];

        foreach ($mappedData as $index => $row) {
            $rowNumber = $row['row_number'] ?? $index + 1;
            try {
                $result = $this->importRow($row, $strategy, $targetLineId);

                if ($result['status'] === 'success') {
                    $successful++;

                    // importRow() has always said which it was; only the caller
                    // never asked, so a re-import of existing orders reported
                    // itself as N creations.
                    if (($result['action'] ?? null) === 'updated') {
                        $updated++;
                    }
                } elseif ($result['status'] === 'skipped') {
                    $skipped++;
                } else {
                    $failed++;
                    $errorLog[] = [
                        'row' => $rowNumber,
                        'error' => $result['error'],
                    ];
                }
            } catch (\Throwable $e) {
                $failed++;
                $errorLog[] = [
                    'row' => $rowNumber,
                    'error' => '该行工单导入失败，请核对数据或联系管理员。',
                ];

                Log::error('CSV import row failed', [
                    'row' => $rowNumber,
                    'exception' => $e::class,
                ]);
            }
        }

        return [
            // `successful` stays created + updated for existing callers.
            'successful' => $successful,
            'updated' => $updated,
            'failed' => $failed,
            'skipped' => $skipped,
            'error_log' => $errorLog,
        ];
    }

    /**
     * Bulk-import work orders from an ERP payload (already-validated array of
     * canonical rows, not CSV). Reuses the same per-row logic as the CSV import
     * but returns an ERP-shaped result that distinguishes created vs updated and
     * carries structured per-row errors ({row, field, message}).
     *
     * With an API key, `update_or_create` is controlled: an order already in
     * production is never overwritten — the differing fields become a change request
     * a manager decides on (see ErpWorkOrderControlService). `results` tells the ERP
     * what happened to each row and the id to read the order back with.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{imported: int, updated: int, skipped: int, change_requested: int, errors: array<int, array{row: int, field: string|null, message: string}>, results: array<int, array<string, mixed>>}
     */
    public function importErp(array $rows, string $strategy, ?ApiKey $apiKey = null): array
    {
        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $changeRequested = 0;
        $errors = [];
        $results = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 1;
            $row['row_number'] = $rowNumber;

            try {
                $result = $this->importRow($row, $strategy, null, $apiKey);

                if ($result['status'] === 'error') {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => $result['field'] ?? null,
                        'message' => $result['error'],
                    ];

                    continue;
                }

                if ($result['status'] === 'success') {
                    $action = ($result['action'] ?? null) === 'updated' ? 'updated' : 'created';
                    $action === 'updated' ? $updated++ : $imported++;
                } elseif ($result['status'] === 'change_requested') {
                    $action = 'change_requested';
                    $changeRequested++;
                } else {
                    $action = 'skipped';
                    $skipped++;
                }

                $entry = [
                    'row' => $rowNumber,
                    'order_no' => (string) $row['order_no'],
                    'id' => $result['id'] ?? null,
                    'action' => $action,
                ];

                if (($result['change_request_id'] ?? null) !== null) {
                    $entry['change_request_id'] = $result['change_request_id'];
                }

                $results[] = $entry;
            } catch (\Throwable $e) {
                $errors[] = ['row' => $rowNumber, 'field' => null, 'message' => '该行工单导入失败，请核对数据或联系管理员。'];

                Log::error('ERP work order import row failed', [
                    'row' => $rowNumber,
                    'exception' => $e::class,
                ]);
            }
        }

        return [
            'imported' => $imported,
            'updated' => $updated,
            'skipped' => $skipped,
            'change_requested' => $changeRequested,
            'errors' => $errors,
            'results' => $results,
        ];
    }

    /**
     * Import work orders from the unified file importer (Admin → Import).
     *
     * Looser than the ERP contract on purpose — this is the path a planner uses
     * with a spreadsheet, not an ERP: only the order number and quantity are
     * required, the line and product type are optional lookups, unknown columns
     * can be kept as `custom:<key>` in extra_data, and a whole file can be pinned
     * to one line and one planning period from the form.
     *
     * @param  list<array<string, mixed>>  $rows  canonical rows from RowMapper
     * @param  array{strategy?: string, target_line_id?: int|string|null, import_week?: int|null, import_month?: int|null, production_year?: int|null}  $options
     * @return array{imported: int, updated: int, skipped: int, errors: array<int, array{row: int, field: string|null, message: string}>}
     */
    public function importFromFile(array $rows, array $options = []): array
    {
        $strategy = $options['strategy'] ?? 'update_or_create';
        $targetLineId = ! empty($options['target_line_id']) ? (int) $options['target_line_id'] : null;
        $targetLine = $targetLineId ? Line::find($targetLineId) : null;

        $period = array_filter([
            'week_number' => ! empty($options['import_week']) ? (int) $options['import_week'] : null,
            'month_number' => ! empty($options['import_month']) ? (int) $options['import_month'] : null,
            'production_year' => ! empty($options['production_year']) ? (int) $options['production_year'] : null,
        ]);

        $lines = Line::pluck('id', 'code');
        $productTypes = ProductType::get(['id', 'code', 'name', 'unit_of_measure'])->keyBy('code');
        $productsById = $productTypes->keyBy('id');
        $templates = [];   // product type id => active template|null, resolved once

        return $this->processRows($rows, function (array $row) use ($strategy, $targetLineId, $targetLine, $period, $lines, $productTypes, $productsById, &$templates) {
            $qty = $row['quantity'] ?? $row['planned_qty'] ?? null;
            if ($error = $this->rowError($row, $qty, 'quantity')) {
                return $error;
            }

            $orderNo = trim((string) $row['order_no']);
            $data = ['planned_qty' => round((float) $qty, 2)];

            if ($targetLineId !== null) {
                if (! $targetLine) {
                    return $this->error('line_code', __('Target line #:id not found', ['id' => $targetLineId]));
                }
                $data['line_id'] = $targetLine->id;
            } elseif (! empty($row['line_code'])) {
                $lineId = $lines[$row['line_code']] ?? null;

                if (! $lineId) {
                    return $this->error('line_code', __("Line ':code' not found", ['code' => $row['line_code']]));
                }
                $data['line_id'] = $lineId;
            }

            $productType = null;

            if (! empty($row['product_type_code'])) {
                $productType = $productTypes[$row['product_type_code']] ?? null;

                if (! $productType) {
                    return $this->error('product_type_code', __("Product type ':code' not found", ['code' => $row['product_type_code']]));
                }
                $data['product_type_id'] = $productType->id;
            }

            foreach (['priority' => 'int', 'due_date' => null, 'description' => null, 'customer_order_no' => null, 'unit_price' => 'float'] as $field => $cast) {
                if (! array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '') {
                    continue;
                }
                $data[$field] = match ($cast) {
                    'int' => (int) $row[$field],
                    'float' => round((float) $row[$field], 2),
                    default => $row[$field],
                };
            }

            $extra = $row['custom'] ?? [];

            if (! empty($row['product_name'])) {
                $extra['product_name'] = $row['product_name'];
            }

            $data = array_merge($data, $period);

            $existing = WorkOrder::where('order_no', $orderNo)->lockForUpdate()->first();
            // A blank product column on update retains the order's current unit.
            $effectiveProduct = $productType ?? ($productsById[$existing?->product_type_id] ?? null);
            if ($error = $this->wholePiecesError($effectiveProduct, $qty, 'quantity')) {
                return $error;
            }

            if ($existing) {
                if ($strategy === 'skip_existing') {
                    return $this->skipped();
                }

                if ($strategy === 'error_on_duplicate') {
                    return $this->error('order_no', __('Duplicate order number: :order', ['order' => $orderNo]));
                }

                if (in_array($existing->status, WorkOrder::TERMINAL_STATUSES, true)) {
                    return $this->skipped();
                }

                if ($existing->execution_release_id || $existing->status !== WorkOrder::STATUS_PENDING) {
                    foreach (['product_type_id', 'line_id', 'planned_qty'] as $field) {
                        if (array_key_exists($field, $data) && $data[$field] != $existing->$field) {
                            return $this->error($field, '工单已下达或进入生产，不能通过导入变更产品、产线或计划数量。');
                        }
                    }
                }

                if ($extra !== []) {
                    $data['extra_data'] = array_merge($existing->extra_data ?? [], $extra);
                }

                $existing->update($data);

                return $this->updated();
            }

            $data['order_no'] = $orderNo;
            $data['status'] = WorkOrder::STATUS_PENDING;
            $data['produced_qty'] = 0;

            if ($extra !== []) {
                $data['extra_data'] = $extra;
            }

            // A product type with an active template gets its process frozen onto
            // the order, as the API path does; without one the order is still
            // created — a supervisor can attach the process when accepting it.
            $template = null;

            if ($productType) {
                $templates[$productType->id] ??= $productType->activeProcessTemplate();
                $template = $templates[$productType->id];
            }

            if ($template) {
                $data['process_snapshot'] = $this->snapshotService->createSnapshot($template);
            }

            WorkOrder::create($data);

            return $this->created();
        });
    }

    private function rowError(array $row, mixed $quantity, string $quantityField): ?array
    {
        if (! is_scalar($row['order_no'] ?? null) || trim((string) $row['order_no']) === '') {
            return $this->error('order_no', '请填写工单号。');
        }
        foreach ([
            'order_no' => 100, 'customer_order_no' => 100, 'line_code' => 100, 'product_type_code' => 100,
            'product_name' => 255, 'customer_name' => 255, 'description' => 2000,
            'external_system' => 50, 'external_ref' => 100, 'change_reason' => 1000,
        ] as $field => $limit) {
            if (isset($row[$field]) && (! is_scalar($row[$field]) || mb_strlen((string) $row[$field]) > $limit
                || str_contains((string) $row[$field], "\0"))) {
                return $this->error($field, "字段内容无效或超过 {$limit} 个字符。");
            }
        }
        if (! is_numeric($quantity) || ! is_finite((float) $quantity)
            || round((float) $quantity, 2) <= 0 || round((float) $quantity, 2) >= 100_000_000) {
            return $this->error($quantityField, '计划数量保留两位小数后必须大于 0 且小于 1 亿。');
        }
        $price = $row['unit_price'] ?? null;
        if ($price !== null && $price !== '' && (! is_numeric($price) || ! is_finite((float) $price)
            || $price < 0 || ($price > 0 && round((float) $price, 2) <= 0) || round((float) $price, 2) >= 10_000_000_000)) {
            return $this->error('unit_price', '单价必须为有效的非负数，最多保留两位小数。');
        }
        $priority = $row['priority'] ?? null;
        if ($priority !== null && $priority !== '' && (! is_numeric($priority) || ! preg_match('/^\d+$/D', (string) $priority) || $priority > 100)) {
            return $this->error('priority', '优先级必须是 0 到 100 之间的整数。');
        }

        return null;
    }

    private function wholePiecesError(?ProductType $product, mixed $quantity, string $field): ?array
    {
        $error = null;
        (new WholePieces($product))->validate($field, $quantity, function () use (&$error, $field) {
            $error = $this->error($field, '按件计数的产品必须填写整数计划数量。');
        });

        return $error;
    }

    protected function importRow(array $row, string $strategy, ?int $targetLineId = null, ?ApiKey $apiKey = null): array
    {
        if ($error = $this->rowError($row, $row['planned_qty'] ?? null, 'planned_qty')) {
            return $error;
        }

        // Find the line: an explicit "assign all rows to this line" override wins
        // over the per-row line_code column (mirrors the web importer).
        if ($targetLineId !== null) {
            $line = Line::find($targetLineId);
            if (! $line) {
                return $this->error('line_code', '未找到指定的目标产线。');
            }
        } else {
            $line = Line::where('code', $row['line_code'] ?? null)->first();
            if (! $line) {
                return $this->error('line_code', '未找到对应的产线，请检查产线编码。');
            }
        }

        // Find product type by code
        $productType = ProductType::where('code', $row['product_type_code'] ?? null)->first();
        if (! $productType) {
            return $this->error('product_type_code', '未找到对应的产品，请检查产品编码。');
        }

        if ($error = $this->wholePiecesError($productType, $row['planned_qty'], 'planned_qty')) {
            return $error;
        }
        $row['planned_qty'] = round((float) $row['planned_qty'], 2);
        if (($row['priority'] ?? null) === '') {
            unset($row['priority']);
        }
        if (isset($row['unit_price']) && $row['unit_price'] !== '') {
            $row['unit_price'] = round((float) $row['unit_price'], 2);
        } else {
            unset($row['unit_price']);
        }

        // Check if work order exists
        $existing = WorkOrder::where('order_no', $row['order_no'])->first();

        if ($existing) {
            return $this->handleExisting($existing, $row, $strategy, $line, $productType, $apiKey);
        } else {
            return $this->createNew($row, $line, $productType);
        }
    }

    /**
     * Handle existing work order based on strategy.
     */
    protected function handleExisting(
        WorkOrder $existing,
        array $row,
        string $strategy,
        Line $line,
        ProductType $productType,
        ?ApiKey $apiKey = null,
    ): array {
        switch ($strategy) {
            case 'update_or_create':
                return $apiKey !== null
                    ? $this->updateExistingControlled($existing, $row, $line, $productType, $apiKey)
                    : $this->updateExisting($existing, $row, $line, $productType);

            case 'skip_existing':
                return ['status' => 'skipped', 'id' => $existing->id, 'message' => '工单已存在。'];

            case 'error_on_duplicate':
                return $this->error('order_no', '工单号已存在。');

            default:
                return ['status' => 'error', 'error' => '导入策略无效。'];
        }
    }

    /**
     * Update existing work order.
     */
    protected function updateExisting(
        WorkOrder $existing,
        array $row,
        Line $line,
        ProductType $productType
    ): array {
        // Don't update if work order is already done or cancelled
        if (in_array($existing->status, ['DONE', 'CANCELLED'])) {
            return ['status' => 'skipped', 'id' => $existing->id, 'message' => '工单已完成或取消。'];
        }

        DB::transaction(function () use ($existing, $row, $line, $productType) {
            $existing->update(array_merge([
                'line_id' => $line->id,
                'product_type_id' => $productType->id,
                'planned_qty' => $row['planned_qty'],
                'priority' => $row['priority'] ?? 0,
                'due_date' => $row['due_date'] ?? null,
                'description' => $row['description'] ?? null,
            ], $this->optionalErpFields($row, $existing)));

            Log::info('Work order updated via CSV import', [
                'order_no' => $existing->order_no,
            ]);
        });

        return ['status' => 'success', 'action' => 'updated', 'id' => $existing->id];
    }

    /**
     * The ERP's update_or_create: applied directly before production starts, turned
     * into a change request once it has (ErpWorkOrderControlService), skipped once
     * the order is finished.
     *
     * The status is decided under a row lock, so an order that starts between the
     * check and the write is never overwritten.
     *
     * @param  array<string, mixed>  $row
     */
    protected function updateExistingControlled(
        WorkOrder $existing,
        array $row,
        Line $line,
        ProductType $productType,
        ApiKey $apiKey,
    ): array {
        return DB::transaction(function () use ($existing, $row, $line, $productType, $apiKey) {
            $locked = WorkOrder::whereKey($existing->id)->lockForUpdate()->firstOrFail();

            if (ErpWorkOrderControlService::isDirect($locked)) {
                return $this->updateExisting($locked, $row, $line, $productType);
            }

            if (! ErpWorkOrderControlService::isControlled($locked)) {
                return ['status' => 'skipped', 'id' => $locked->id, 'message' => '工单已结束。'];
            }

            $diff = $this->control->diffForRow($locked, $row, $line, $productType);

            if ($diff['locked_field'] !== null) {
                return [
                    'status' => 'error',
                    'field' => $diff['locked_field'],
                    'error' => __('Field :field cannot be changed while the order is in production. Use a change request in OpenMES.', [
                        'field' => $diff['locked_field'],
                    ]),
                ];
            }

            $outcome = $this->control->proposeUpdate($locked, $diff['changes'], $apiKey, $row['change_reason'] ?? null);

            return [
                'status' => $outcome['action'],
                'id' => $locked->id,
                'change_request_id' => $outcome['change_request_id'],
            ];
        });
    }

    /**
     * Create new work order.
     */
    protected function createNew(array $row, Line $line, ProductType $productType): array
    {
        $workOrder = DB::transaction(function () use ($row, $line, $productType) {
            // The newest active version: older versions stay active while their
            // orders finish, so "any active one" would be nondeterministic.
            $processTemplate = $productType->activeProcessTemplate();

            if (! $processTemplate) {
                throw new \Exception('该产品没有启用的工艺模板。');
            }

            // Generate process snapshot
            $snapshot = $this->snapshotService->createSnapshot($processTemplate);

            $workOrder = WorkOrder::create(array_merge([
                'order_no' => $row['order_no'],
                'line_id' => $line->id,
                'product_type_id' => $productType->id,
                'process_snapshot' => $snapshot,
                'planned_qty' => $row['planned_qty'],
                'produced_qty' => 0,
                'status' => 'PENDING',
                'priority' => $row['priority'] ?? 0,
                'due_date' => $row['due_date'] ?? null,
                'description' => $row['description'] ?? null,
            ], $this->optionalErpFields($row)));

            Log::info('Work order created via CSV import', [
                'order_no' => $row['order_no'],
            ]);

            return $workOrder;
        });

        return ['status' => 'success', 'action' => 'created', 'id' => $workOrder->id];
    }

    /**
     * ERP-only columns applied on top of the shared create/update set, and only
     * when present in the row. The legacy CSV path normally never supplies them,
     * but its column mapping is free-form, so price_currency is re-checked here.
     *
     * extra_data is stored as sent on create and shallow-merged over the stored
     * value on update, so keys written by other paths (file import, line views)
     * survive an ERP re-import.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function optionalErpFields(array $row, ?WorkOrder $existing = null): array
    {
        $fields = [];

        if (array_key_exists('customer_order_no', $row) && $row['customer_order_no'] !== null) {
            $fields['customer_order_no'] = $row['customer_order_no'];
        }

        if (array_key_exists('unit_price', $row) && $row['unit_price'] !== null) {
            $fields['unit_price'] = $row['unit_price'];
        }

        foreach (['external_system', 'external_ref', 'customer_name', 'price_currency'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $fields[$key] = is_string($row[$key]) ? trim($row[$key]) : $row[$key];
            }
        }

        // The ERP request validates the currency, but the legacy CSV import
        // shares this path and its column mapping accepts any field name, so a
        // mapped price_currency column would land here unchecked. Keep only a
        // supported code; anything else leaves the stored currency alone.
        if (isset($fields['price_currency'])) {
            $currency = CurrencyRegistry::normalise((string) $fields['price_currency']);
            if (in_array($currency, CurrencyRegistry::codes(), true)) {
                $fields['price_currency'] = $currency;
            } else {
                unset($fields['price_currency']);
            }
        }

        if (array_key_exists('extra_data', $row) && is_array($row['extra_data'])) {
            $fields['extra_data'] = $existing
                ? array_merge($existing->extra_data ?? [], $row['extra_data'])
                : $row['extra_data'];
        }

        return $fields;
    }
}
